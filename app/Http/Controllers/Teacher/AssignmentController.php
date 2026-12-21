<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\StoreAssignmentRequest;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\Test;
use App\Models\User;
use App\Notifications\AssignmentPublishedNotification;
use App\Services\AssignmentReportService;
use App\Services\AssignmentService;
use App\Services\AttemptEngine;
use App\Support\PdfDocument;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssignmentController extends Controller
{
    /** @return Builder<Assignment> */
    private function getTeacherAssignmentsQuery(User $user): Builder
    {
        return Assignment::query()
            ->whereHas('classroom', function ($query) use ($user) {
                $query->when($user->role !== 'admin', fn ($q) => $q->where(fn ($scope) => $scope
                    ->where('owner_id', $user->id)
                    ->orWhereHas('coTeachers', fn ($teachers) => $teachers->whereKey($user->id))));
            });
    }

    public function index(): View|RedirectResponse
    {
        $user = auth()->user();
        $assignment = $this->getTeacherAssignmentsQuery($user)->latest('updated_at')->first();

        if ($assignment) {
            return redirect()->route('teacher.assignments.show', $assignment);
        }

        $assignments = collect();
        $report = null;
        $origin = 'workspace';

        return view('teacher.assignments.show', compact('assignment', 'assignments', 'report', 'origin'));
    }

    public function store(StoreAssignmentRequest $request, Classroom $classroom, AssignmentService $service): RedirectResponse
    {
        $this->authorize('manage', $classroom);
        abort_if($classroom->status === 'archived', 409, 'Archived classes are read-only.');
        $assignableTeacher = $request->user()->role === 'admin' ? $classroom->owner : $request->user();
        $test = Test::assignableTo($assignableTeacher)->whereKey($request->integer('test_id'))->first();
        if (!$test) throw ValidationException::withMessages(['test_id' => 'Select one of your active or shared active tests.']);
        $teacherId = $request->user()->role === 'admin' ? $classroom->owner_id : $request->user()->id;
        $assignment = DB::transaction(function () use ($request, $classroom, $service, $teacherId) {
            $data = $request->validated();
            $data['assign_type'] = $data['assign_type'] ?? 'full';
            if ($data['assign_type'] === 'full') {
                $data['section_type'] = null;
            }
            $targetAudience = $data['target_audience'] ?? 'all';
            $targetStudentIds = $targetAudience === 'specific' ? ($data['student_ids'] ?? []) : null;
            unset($data['student_ids']);

            $assignment = Assignment::create($data + [
                'classroom_id' => $classroom->id,
                'teacher_id' => $teacherId,
                'target_audience' => $targetAudience,
                'clock_mode' => $data['clock_mode'] ?? 'chained',
            ]);

            return $service->publish($assignment, $targetStudentIds);
        });
        $assignment->load('recipients.student');
        $assignment->recipients->each(fn ($recipient) => $recipient->student->notify(new AssignmentPublishedNotification($assignment)));
        return back()->with('success', 'Assignment created. Students were notified.');
    }

    public function show(Assignment $assignment, AssignmentReportService $reports, AttemptEngine $engine): View
    {
        $this->authorize('view', $assignment);

        // Third catch-up point. The report is where "in progress" is read as a fact
        // about a student, so an attempt whose clock expired hours ago must not
        // still be listed that way because cron is down.
        foreach ($engine->candidateCascadeAttemptsQuery()->where('assignment_id', $assignment->id)->get() as $running) {
            $engine->cascadeExpire($running);
        }

        $user = auth()->user();
        $assignments = $this->getTeacherAssignmentsQuery($user)
            ->with(['classroom', 'test'])
            ->withCount('attempts')
            ->latest('updated_at')
            ->get();

        $report = $reports->build($assignment, perPage: 0, includeAnalysis: false);
        $origin = request('from') === 'workspace' ? 'workspace' : 'class';
        return view('teacher.assignments.show', compact('assignment', 'assignments', 'report', 'origin'));
    }

    public function exportCsv(Assignment $assignment, AssignmentReportService $reports): StreamedResponse
    {
        $this->authorize('view', $assignment);
        $report = $reports->build($assignment, perPage: null, includeAnalysis: false);
        $filename = sprintf('assignment-results-%s.csv', \Illuminate\Support\Str::slug($assignment->title ?: 'assignment'));

        return response()->streamDownload(function () use ($report, $assignment) {
            $handle = fopen('php://output', 'w');
            $headers = ['Student', 'Email', 'Status', 'Attempts', 'Best estimate'];
            if ($assignment->assign_type !== 'section') {
                $headers[] = 'Est. R&W';
                $headers[] = 'Est. Math';
            }
            fputcsv($handle, $headers);

            foreach ($report['rows'] as $row) {
                $status = $row['recipient']->status === 'withdrawn'
                    ? 'Withdrawn'
                    : ($row['in_progress'] ? 'In progress' : ($row['best'] ? ($row['late'] ? 'Completed late' : 'Completed') : 'Not started'));
                $best = $row['best'];
                $bestScore = $best
                    ? ($assignment->assign_type === 'section'
                        ? ($assignment->section_type === 'reading_writing' ? $best->score_reading_writing : $best->score_math)
                        : $best->total_score)
                    : null;

                $maxAllowed = $row['recipient']->maxAllowedAttempts();
                $line = [
                    $row['recipient']->student->name,
                    $row['recipient']->student->email,
                    $status,
                    $maxAllowed === null
                        ? $row['completed_count'].' / Unlimited'
                        : $row['completed_count'].' / '.$maxAllowed.($row['recipient']->extra_attempts > 0 ? ' (+'.$row['recipient']->extra_attempts.' bonus)' : ''),
                    $bestScore ?? '—',
                ];
                if ($assignment->assign_type !== 'section') {
                    $line[] = $best ? ($best->score_reading_writing ?? '—') : '—';
                    $line[] = $best ? ($best->score_math ?? '—') : '—';
                }
                fputcsv($handle, $line);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function exportPrint(Assignment $assignment, AssignmentReportService $reports): Response
    {
        $this->authorize('view', $assignment);
        $report = $reports->build($assignment, perPage: null);
        $filename = sprintf('assignment-results-%s.pdf', \Illuminate\Support\Str::slug($assignment->title ?: 'assignment'));
        $subject = trim(($assignment->classroom->name ? $assignment->classroom->name.' · ' : '').($assignment->title ?: 'Assignment'));

        return PdfDocument::render(
            'teacher.assignments.export-print',
            compact('assignment', 'report'),
            'landscape',
            'Class Performance Report',
            $subject,
            'en'
        )->stream($filename);
    }

    public function attemptMonitor(Request $request, Assignment $assignment, User $student, AssignmentReportService $reports): JsonResponse
    {
        $this->authorize('view', $assignment);
        $recipient = $assignment->recipients()->where('student_id', $student->id)->firstOrFail();
        $row = $reports->buildRecipient($assignment, $recipient);
        abort_if($row['attempts']->isEmpty(), 404);

        $requestedAttemptId = $request->integer('active_attempt');
        $initialAttempt = $row['attempts']->firstWhere('id', $requestedAttemptId)
            ?? $row['attempts']->firstWhere('status', 'in_progress')
            ?? $row['attempts']->sortByDesc('attempt_number')->first();
        $attemptModalId = 'attempts-'.$assignment->id.'-'.$student->id;

        return response()->json([
            'html' => view('teacher.assignments.partials.attempt-monitor', compact(
                'assignment', 'row', 'initialAttempt', 'attemptModalId'
            ))->render(),
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    public function studentAttempt(Request $request, Assignment $assignment, User $student, AssignmentReportService $reports): View
    {
        $this->authorize('view', $assignment);
        $recipient = $assignment->recipients()->where('student_id', $student->id)->firstOrFail();
        $row = $reports->buildRecipient($assignment, $recipient);
        abort_if($row['attempts']->isEmpty(), 404);

        $requestedAttemptId = $request->integer('active_attempt');
        $initialAttempt = $row['attempts']->firstWhere('id', $requestedAttemptId)
            ?? $row['attempts']->firstWhere('status', 'in_progress')
            ?? $row['attempts']->sortByDesc('attempt_number')->first();
        $attemptModalId = 'attempts-'.$assignment->id.'-'.$student->id;

        $studentIdsWithAttempts = $assignment->attempts()->distinct()->pluck('user_id');
        $orderedStudentIds = $assignment->recipients()->orderBy('id')->pluck('student_id')->values()
            ->filter(fn ($id) => $studentIdsWithAttempts->contains($id))
            ->values();
        $currentIndex = $orderedStudentIds->search($student->id);
        $prevStudentId = $currentIndex !== false && $currentIndex > 0 ? $orderedStudentIds[$currentIndex - 1] : null;
        $nextStudentId = $currentIndex !== false && $currentIndex < $orderedStudentIds->count() - 1 ? $orderedStudentIds[$currentIndex + 1] : null;

        $user = auth()->user();
        $assignments = $this->getTeacherAssignmentsQuery($user)
            ->with(['classroom', 'test'])
            ->withCount('attempts')
            ->latest('updated_at')
            ->get();

        return view('teacher.assignments.student-attempt', compact(
            'assignment', 'assignments', 'row', 'initialAttempt', 'attemptModalId', 'student', 'prevStudentId', 'nextStudentId'
        ));
    }

    public function questionPreview(Request $request, Assignment $assignment, \App\Models\UserTestAnswer $userAnswer): View
    {
        $this->authorize('view', $assignment);
        abort_unless($userAnswer->userTest->assignment_id === $assignment->id, 403);

        $userAnswer->loadMissing([
            'userTest',
            'module.section',
            'question.passage',
            'question.answerChoices',
            'question.sprCorrectAnswers',
            'question.explanation',
        ]);

        $isInProgress = $userAnswer->userTest->status === 'in_progress';
        $correct = $userAnswer->question?->sprCorrectAnswers->pluck('answer')->implode(', ') 
            ?: $userAnswer->question?->answerChoices->firstWhere('is_correct', true)?->label;

        $context = [
            'sectionName' => $userAnswer->module?->section->name ?? 'Question',
            'moduleNumber' => $userAnswer->module?->module_number,
            'questionNumber' => $userAnswer->question_snapshot['question_number'] ?? null,
        ];

        return view('teacher.assignments.partials.question-preview', compact('userAnswer', 'isInProgress', 'correct', 'context'));
    }

    public function update(StoreAssignmentRequest $request, Assignment $assignment): RedirectResponse
    {
        $this->authorize('manage', $assignment);
        abort_if($assignment->classroom->status === 'archived', 409, 'Archived classes are read-only.');

        if ($request->has('test_id') && $request->integer('test_id') !== (int) $assignment->test_id) {
            throw ValidationException::withMessages(['test_id' => 'The assigned test cannot be changed.']);
        }

        $used = (int) $assignment->attempts()->max('attempt_number');
        $nextLimit = $request->integer('attempt_limit');
        if ($nextLimit > 0 && $nextLimit < $used) {
            throw ValidationException::withMessages(['attempt_limit' => "Attempt limit cannot be lower than {$used}."]);
        }

        $assignment->update($request->only([
            'title',
            'instructions',
            'available_at',
            'due_at',
            'attempt_limit',
        ]));

        return back()->with('success', 'Assignment updated.');
    }

    public function publish(Assignment $assignment, AssignmentService $service): \Illuminate\Http\RedirectResponse
    {
        $this->authorize('manage', $assignment);
        $assignment = $service->publish($assignment);
        $assignment->load('recipients.student');
        $assignment->recipients->each(fn ($recipient) => $recipient->student->notify(new AssignmentPublishedNotification($assignment)));
        return back()->with('success', 'Assignment published. Students were notified.');
    }

    public function close(Assignment $assignment, AssignmentService $service): \Illuminate\Http\RedirectResponse
    {
        $this->authorize('manage', $assignment);
        $service->close($assignment);
        return back()->with('success', 'Assignment closed.');
    }

    public function reopen(Assignment $assignment, AssignmentService $service): \Illuminate\Http\RedirectResponse
    {
        $this->authorize('manage', $assignment);
        $service->reopen($assignment);
        return back()->with('success', 'Assignment reopened.');
    }

    public function destroy(Assignment $assignment, AssignmentService $service): \Illuminate\Http\RedirectResponse
    {
        $this->authorize('manage', $assignment);
        abort_if($assignment->classroom->status === 'archived', 409, 'Archived classes are read-only.');
        $classroom = $assignment->classroom;
        $service->delete($assignment);
        return redirect()->route('teacher.classes.show', $classroom)->with('success', 'Assignment deleted.');
    }

    public function analysisData(Assignment $assignment, AssignmentReportService $reports): JsonResponse
    {
        $this->authorize('view', $assignment);
        return response()->json($reports->buildAnalysisSummary($assignment));
    }

    public function exportAnalysisJson(Assignment $assignment, AssignmentReportService $reports): JsonResponse
    {
        $this->authorize('view', $assignment);

        $payload = $reports->buildMissedQuestionsExport($assignment);
        $filename = sprintf('question-analysis-missed-%s.json', \Illuminate\Support\Str::slug($assignment->title ?: 'assignment'));

        return response()
            ->json($payload, 200, [
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function questionInspection(Assignment $assignment, \App\Models\Question $question, AssignmentReportService $reports): JsonResponse
    {
        $this->authorize('view', $assignment);
        abort_unless($reports->assignmentContainsQuestion($assignment, $question), 404);

        return response()->json($reports->buildQuestionInspection($assignment, $question));
    }

    public function updateVersion(Request $request, Assignment $assignment, AssignmentService $service): JsonResponse|RedirectResponse
    {
        $this->authorize('manage', $assignment);
        $validated = $request->validate([
            'expected_version' => 'required|integer',
            'requested_version' => 'required|integer',
        ]);

        $updated = $service->updateVersion(
            $assignment,
            (int) $validated['expected_version'],
            (int) $validated['requested_version'],
            $request->user()
        );

        $msg = sprintf('This assignment will use version %d. No students have started yet.', $validated['requested_version']);

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => $msg,
                'data' => $updated,
            ]);
        }

        return back()->with('success', $msg);
    }
}

<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\UserTest;
use App\Services\AssignmentService;
use App\Services\AttemptEngine;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $classroom = null;

        if ($request->filled('classroom') && $request->input('classroom') !== 'all') {
            $classroom = Classroom::query()
                ->whereKey($request->integer('classroom'))
                ->whereHas('memberships', fn ($query) => $query
                    ->where('student_id', $user->id)
                    ->where('status', 'active'))
                ->firstOrFail();
        }

        $classrooms = Classroom::whereHas('memberships', fn ($query) => $query
            ->where('student_id', $user->id)
            ->where('status', 'active'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $assignments = Assignment::whereHas('recipients', fn ($query) => $query->where('student_id', $user->id)->where('status', 'active'))
            ->when($classroom, fn ($query) => $query->where('classroom_id', $classroom->id))
            ->whereIn('status', ['published', 'closed'])
            ->with($this->assignmentRelations($user->id))
            ->latest('published_at')
            ->get();

        $assignment = ($classroom ? $assignments->firstWhere('classroom_id', $classroom->id) : null) ?? $assignments->first();
        if ($assignment) {
            $assignment->load($this->assignmentRelations($user->id, deepTest: true));
        }

        $recipient = $assignment?->recipients->first();

        return view('student.assignments.show', compact('user', 'assignment', 'assignments', 'classroom', 'classrooms', 'recipient'));
    }
    public function show(Request $request, Assignment $assignment): View
    {
        $this->authorize('view', $assignment);

        $user = $request->user();
        $classroom = null;

        if ($request->filled('classroom')) {
            $classroom = Classroom::query()
                ->whereKey($request->integer('classroom'))
                ->whereHas('memberships', fn ($query) => $query
                    ->where('student_id', $user->id)
                    ->where('status', 'active'))
                ->firstOrFail();
        }

        $classrooms = Classroom::whereHas('memberships', fn ($query) => $query
            ->where('student_id', $user->id)
            ->where('status', 'active'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $assignments = Assignment::whereHas('recipients', fn ($query) => $query->where('student_id', $user->id)->where('status', 'active'))
            ->when($classroom, fn ($query) => $query->where('classroom_id', $classroom->id))
            ->whereIn('status', ['published', 'closed'])
            ->with($this->assignmentRelations($user->id))
            ->latest('published_at')
            ->get();

        $assignment->load($this->assignmentRelations($user->id, deepTest: true));

        $recipient = $assignment->recipients->first();

        return view('student.assignments.show', compact('user', 'assignment', 'assignments', 'classroom', 'classrooms', 'recipient'));
    }

    public function start(Assignment $assignment, AssignmentService $service, AttemptEngine $engine): RedirectResponse
    {
        $this->authorize('view', $assignment);

        // Catch-up before resuming. The scheduled sweep normally gets here first,
        // but this route is the one place a student can be holding an attempt whose
        // time ran out while the tab was closed — so it must close it out itself
        // rather than reopen a module the clock already ended. Runs before
        // startOrResume() so an exhausted attempt is `completed` by the time the
        // attempt-limit check reads it.
        $finalized = null;
        foreach ($this->runningAttempts($assignment) as $running) {
            if ($engine->cascadeExpire($running) > 0) {
                $finalized = $running->fresh();
            }
        }

        if ($finalized && $finalized->status === 'completed') {
            return redirect()->route('student.scores.show', $finalized)
                ->with('success', 'Your time ran out, so this attempt was submitted automatically.');
        }

        $attempt = $service->startOrResume($assignment, auth()->user());
        $module = $attempt->currentModule;
        abort_unless((bool) $module, 422, 'Assigned test has no module.');
        return redirect()->route('engine.session', ['ulid' => $module->ulid, 'attempt' => $attempt->ulid]);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, UserTest>
     */
    private function runningAttempts(Assignment $assignment): \Illuminate\Database\Eloquent\Collection
    {
        return UserTest::where('assignment_id', $assignment->id)
            ->where('user_id', auth()->id())
            ->where('status', 'in_progress')
            ->get();
    }

    /** @return array<int|string, mixed> */
    private function assignmentRelations(int $userId, bool $deepTest = false): array
    {
        return [
            'classroom',
            $deepTest ? 'test.sections.modules' : 'test',
            'recipients' => fn ($q) => $q->where('student_id', $userId),
            'attempts' => fn ($q) => $q->where('user_id', $userId)->with('feedbackAuthor')->latest(),
        ];
    }
}

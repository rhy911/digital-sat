<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Section;
use App\Models\Test;
use App\Models\UserTest;
use App\Services\AttemptEngine;
use App\Services\ScoreReportService;
use App\Support\PdfDocument;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ScoreController extends Controller
{
    public function __construct(private readonly ScoreReportService $reportService) {}

    public function index(): \Illuminate\Http\RedirectResponse|\Illuminate\View\View
    {
        $user = Auth::user();
        $latest = UserTest::where('user_id', $user->id)
            ->visibleInGuestAnalytics($user)
            ->where('status', 'completed')
            ->excludingAbsorbedSections()
            ->orderBy('completed_at', 'desc')
            ->first();

        if (! $latest) {
            return view('student.scores.empty', ['user' => $user]);
        }

        return redirect()->route('student.scores.show', $latest);
    }

    public function show(UserTest $userTest, AttemptEngine $engine): \Illuminate\Http\RedirectResponse|\Illuminate\View\View|\Illuminate\Http\Response
    {
        $authUser = Auth::user();
        $this->authorize('view', $userTest);
        if (\Illuminate\Support\Facades\Gate::denies('viewAnalysis', $userTest)) {
            if (request()->wantsJson()) {
                abort(403, 'An account is required to view full question analysis.');
            }

            return redirect()->route('public-trial.result', $userTest);
        }

        if ($userTest->status !== 'completed') {
            if ($authUser->is_guest) {
                if ($userTest->status === 'in_progress' && $userTest->current_module_id && $userTest->currentModule) {
                    return redirect()->to(
                        route('engine.session', ['ulid' => $userTest->currentModule->ulid]).'?attempt='.$userTest->ulid
                    );
                }

                return redirect()->route('exam-join.entry');
            }

            if ($authUser->role === 'student') {
                if ($userTest->status === 'in_progress') {
                    return redirect()->route('my-practice', $userTest);
                }

                return redirect()->route('home.practice')->with('error', 'That practice attempt is no longer available.');
            }

            return response()->view('student.scores.unavailable', [
                'user' => $userTest->user,
                'authUser' => $authUser,
                'userTest' => $userTest,
            ], 409);
        }

        $userTest->loadMissing(['user', 'assignment.classroom', 'examSession']);

        if ($authUser->is_guest) {
            $attempts = collect([$userTest->loadMissing('test')]);
        } else {
            $attemptsQuery = UserTest::with(['test', 'assignment.classroom', 'examSession'])
                ->visibleInGuestAnalytics($authUser)
                ->where('user_id', $userTest->user_id)
                ->where('status', 'completed')
                ->excludingAbsorbedSections()
                ->orderBy('completed_at', 'desc');

            if ($authUser->role === 'teacher') {
                $attemptsQuery->where(function ($query) use ($authUser) {
                    $query->whereHas('assignment.classroom', function ($cq) use ($authUser) {
                        $cq->where('owner_id', $authUser->id)
                            ->orWhereHas('coTeachers', fn ($teachers) => $teachers->whereKey($authUser->id));
                    })->orWhereHas('examSession', function ($eq) use ($authUser) {
                        $eq->where('teacher_id', $authUser->id);
                    });
                });
            }

            $attempts = $attemptsQuery->get();

            // An absorbed section attempt is hidden from the list but can still be
            // opened directly (e.g. from an assignment report) — keep it visible so
            // the sidebar always contains the attempt being shown.
            if (! $attempts->contains('id', $userTest->id)) {
                $attempts = $attempts->push($userTest->loadMissing('test'))->sortByDesc('completed_at')->values();
            }
        }

        $classroom = $userTest->assignment?->classroom;
        $progressUrl = match (true) {
            $authUser->role === 'student' => route('student.progress'),
            $authUser->role === 'teacher' && (bool) $classroom => route('teacher.classes.students.progress', [
                'classroom' => $classroom,
                'student' => $userTest->user_id,
            ]),
            $authUser->role === 'teacher' => route('teacher.progress'),
            default => route('student.progress'),
        };

        $sectionMergeState = null;
        $remainingSectionPractice = null;
        $mergeTargetTestId = null;

        if (! $authUser->is_guest && (int) $authUser->id === (int) $userTest->user_id
            && $userTest->attempt_type === 'section'
            && $userTest->exam_session_id === null && ! $userTest->is_public_trial && $userTest->test) {
            $userTest->loadMissing(['test.sections', 'test.family.currentPublishedTest', 'mergeAliasAsSource']);
            if ($userTest->mergeAliasAsSource === null) {
                $sectionMergeState = $engine->serializeMergeState((int) $authUser->id, $userTest->test);
                $family = $userTest->test->family;
                $preferredTest = ($family && $family->is_published && $family->currentPublishedTest)
                    ? $family->currentPublishedTest
                    : $userTest->test;
                $mergeTargetTestId = (int) $preferredTest->id;

                if ($sectionMergeState['supports_section_practice'] && $userTest->section_type) {
                    $isTargetLaunchable = $preferredTest->status === 'active'
                        && $preferredTest->superseded_at === null
                        && (! $family || $family->is_published)
                        && Test::visibleTo($authUser)->whereKey($preferredTest->id)->exists();

                    if ($isTargetLaunchable) {
                        $oppositeType = $userTest->section_type === Section::TYPE_RW
                            ? Section::TYPE_MATH
                            : Section::TYPE_RW;
                        $remainingSectionPractice = [
                            'label' => $oppositeType === Section::TYPE_RW ? 'Reading & Writing' : 'Math',
                            'url' => route('home.practice', [
                                'test_id' => $mergeTargetTestId,
                                'section' => $oppositeType,
                            ]),
                        ];
                    }
                }
            }
        }

        return view('student.scores.show', array_merge(
            [
                'user' => $userTest->user,
                'authUser' => $authUser,
                'attempts' => $attempts,
                'selectedUlid' => $userTest->ulid,
                'progressUrl' => $progressUrl,
                'sectionMergeState' => $sectionMergeState,
                'mergeTargetTestId' => $mergeTargetTestId,
                'remainingSectionPractice' => $remainingSectionPractice,
            ],
            $this->reportService->buildReportData($this->loadForReport($userTest))
        ));
    }

    public function exportPdf(UserTest $userTest): \Symfony\Component\HttpFoundation\StreamedResponse|\Illuminate\Http\Response
    {
        $this->authorize('view', $userTest);
        $this->authorize('viewAnalysis', $userTest);
        abort_if($userTest->status !== 'completed', 409, 'Score report PDF is unavailable until the attempt is completed.');

        $report   = $this->reportService->buildReportData($this->loadForReport($userTest));
        $filename = sprintf(
            'score-report-%s-%s.pdf',
            Str::slug($report['userTest']->test->title ?: 'test-result'),
            optional($report['userTest']->completed_at)->format('Y-m-d') ?: now()->format('Y-m-d')
        );

        return PdfDocument::render(
            'student.scores.export-pdf',
            $report,
            'portrait',
            'Practice Score Report',
            (string) ($report['userTest']->test->title ?: 'Score Report'),
            'en'
        )->stream($filename);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function loadForReport(UserTest $userTest): UserTest
    {
        $relations = [
            'test',
            'user',
            'examSession',
            'assignment.classroom',
            'scoreConversionSet',
            'userAnswers.module',
            'userAnswers.question.explanation',
            'userAnswers.question.answerChoices',
            'userAnswers.question.sprCorrectAnswers',
            'userAnswers.question.passage',
        ];
        if (Schema::hasTable('user_test_answer_reviews')) {
            $relations[] = 'userAnswers.review';
        }
        $userTest->load($relations);

        return $userTest;
    }
}

<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\CommerceOffer;
use App\Models\Section;
use App\Models\Test;
use App\Models\UserTest;
use App\Models\UserTestAnswer;
use App\Models\UserTestAnswerReview;
use App\Services\AttemptEngine;
use App\Services\ScoreReportService;
use App\Support\PdfDocument;
use App\Support\SatTaxonomy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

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

    public function errorLog(Request $request): View
    {
        $user = $request->user();
        abort_if($user->is_guest, 403);

        $baseQuery = UserTestAnswer::missedFor($user);
        $errorLabels = UserTestAnswerReview::ERROR_LABELS;

        $totalMistakes = (clone $baseQuery)->count();
        $missedQuestionIds = $totalMistakes > 0
            ? (clone $baseQuery)->distinct()->pluck('user_test_answers.question_id')->map(fn ($id) => (int) $id)->values()->all()
            : [];
        $clearedQuestionIds = UserTestAnswer::clearedQuestionIds($user, $missedQuestionIds);
        $clearedLookup = array_flip($clearedQuestionIds);
        $clearedCount = $clearedQuestionIds === []
            ? 0
            : (clone $baseQuery)->whereIn('user_test_answers.question_id', $clearedQuestionIds)->count();
        $unresolvedCount = max(0, $totalMistakes - $clearedCount);

        $classifiedCount = $totalMistakes > 0
            ? (clone $baseQuery)
                ->join('user_test_answer_reviews as r', 'r.user_test_answer_id', '=', 'user_test_answers.id')
                ->whereRaw('COALESCE(r.teacher_error_type, r.student_error_type) IS NOT NULL')
                ->count()
            : 0;

        $status = in_array((string) $request->query('status', 'unresolved'), ['unresolved', 'cleared', 'all'], true)
            ? (string) $request->query('status', 'unresolved')
            : 'unresolved';
        $section = in_array((string) $request->query('section'), ['reading_writing', 'math'], true)
            ? (string) $request->query('section')
            : '';
        $domain = trim((string) $request->query('domain', ''));
        $errorType = (string) $request->query('error_type', '');
        if ($errorType !== 'unclassified' && ! array_key_exists($errorType, $errorLabels)) {
            $errorType = '';
        }
        $search = trim((string) $request->query('q', ''));

        $snapshotDomainSql = "CASE WHEN JSON_VALID(user_test_answers.question_snapshot) THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(user_test_answers.question_snapshot, '$.skill_domain')), 'null'), '') END";
        $effectiveDomainSql = "COALESCE({$snapshotDomainSql}, q.skill_domain)";
        $snapshotSectionSql = "CASE WHEN JSON_VALID(user_test_answers.question_snapshot) THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(user_test_answers.question_snapshot, '$.section_type')), 'null'), '') END";
        $effectiveSectionSql = "COALESCE({$snapshotSectionSql}, sec.type, q.section_type)";
        $isBlankSql = "(user_test_answers.selected_answer IS NULL OR user_test_answers.selected_answer = '')";

        $availableDomains = (clone $baseQuery)
            ->leftJoin('questions as q', 'q.id', '=', 'user_test_answers.question_id')
            ->selectRaw("{$effectiveDomainSql} AS skill_domain")
            ->distinct()
            ->pluck('skill_domain')
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->mapWithKeys(fn (string $key) => [$key => SatTaxonomy::domainLabel($key)])
            ->sort()
            ->all();

        $filteredQuery = (clone $baseQuery)
            ->select('user_test_answers.*')
            ->leftJoin('questions as q', 'q.id', '=', 'user_test_answers.question_id');
        if ($status === 'unresolved') {
            $filteredQuery->whereNotIn('user_test_answers.question_id', $clearedQuestionIds);
        } elseif ($status === 'cleared') {
            $filteredQuery->whereIn('user_test_answers.question_id', $clearedQuestionIds);
        }
        if ($section !== '') {
            $filteredQuery
                ->leftJoin('modules as m', 'm.id', '=', 'user_test_answers.module_id')
                ->leftJoin('sections as sec', 'sec.id', '=', 'm.section_id')
                ->whereRaw("LOWER({$effectiveSectionSql}) = ?", [$section]);
        }
        if ($domain !== '') {
            $filteredQuery->whereRaw("{$effectiveDomainSql} = ?", [$domain]);
        }
        if ($errorType === 'unclassified') {
            $filteredQuery->whereRaw("NOT {$isBlankSql}")
                ->whereDoesntHave('review', fn ($reviewQuery) => $reviewQuery->whereRaw('COALESCE(teacher_error_type, student_error_type) IS NOT NULL'));
        } elseif ($errorType === 'omitted') {
            $filteredQuery->where(function ($query) use ($isBlankSql): void {
                $query->whereHas('review', fn ($reviewQuery) => $reviewQuery->whereRaw("COALESCE(teacher_error_type, student_error_type) = 'omitted'"))
                    ->orWhere(fn ($blankQuery) => $blankQuery->whereRaw($isBlankSql)
                        ->whereDoesntHave('review', fn ($reviewQuery) => $reviewQuery->whereRaw('COALESCE(teacher_error_type, student_error_type) IS NOT NULL')));
            });
        } elseif ($errorType !== '') {
            $filteredQuery->whereHas('review', fn ($reviewQuery) => $reviewQuery->whereRaw('COALESCE(teacher_error_type, student_error_type) = ?', [$errorType]));
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $matchingDomainKeys = collect($availableDomains)
                ->filter(fn (string $label) => str_contains(strtolower($label), strtolower($search)))
                ->keys()
                ->values()
                ->all();

            $filteredQuery->where(function ($query) use ($like, $effectiveDomainSql, $matchingDomainKeys): void {
                $query->whereHas('userTest.test', fn ($testQuery) => $testQuery->where('title', 'like', $like))
                    ->orWhereRaw("{$effectiveDomainSql} like ?", [$like])
                    ->orWhereHas('review', fn ($reviewQuery) => $reviewQuery->where('student_note', 'like', $like));
                if ($matchingDomainKeys !== []) {
                    $placeholders = implode(', ', array_fill(0, count($matchingDomainKeys), '?'));
                    $query->orWhereRaw("{$effectiveDomainSql} IN ({$placeholders})", $matchingDomainKeys);
                }
            });
        }

        $answers = $filteredQuery
            ->with(['userTest.test', 'module.section', 'question.answerChoices', 'question.sprCorrectAnswers', 'review'])
            ->orderByDesc('user_test_answers.id')
            ->paginate(20)
            ->withQueryString();

        $positions = $this->reportService->questionPositionsFor($answers->getCollection());

        $entries = $answers->through(function (UserTestAnswer $answer) use ($errorLabels, $positions, $clearedLookup): array {
            $question = $answer->question;
            $module = $answer->module;
            $section = $module?->section;
            $userTest = $answer->userTest;
            $rawSection = ($question ? $question->section_type : null)
                ?? ($section ? $section->type : null)
                ?? 'reading_writing';
            $sectionKey = in_array($rawSection, ['math', 'Math'], true) ? 'math' : 'reading_writing';
            $domainKey = (string) ($question ? ($question->skill_domain ?? 'other') : 'other');
            $domainLabel = $this->reportService->domainLabel($domainKey);
            $questionNumber = (int) (($question ? $question->module_position : null)
                ?? $positions->get("{$answer->module_id}:{$answer->question_id}")
                ?? $answer->id);
            $review = $answer->relationLoaded('review') ? $answer->review : null;
            $test = $userTest?->test;
            $testTitle = ($test !== null ? $test->title : null) ?? 'Practice test';

            return [
                'isCleared' => isset($clearedLookup[(int) $answer->question_id]),
                'testTitle' => $testTitle,
                'sectionLabel' => $sectionKey === 'math' ? 'Math' : 'Reading & Writing',
                'moduleNumber' => $module?->module_number,
                'questionNumber' => $questionNumber,
                'domainLabel' => $domainLabel,
                'difficulty' => ucfirst((string) (($question ? $question->difficulty : null) ?: 'standard')),
                'yourAnswer' => ($answer->selected_answer !== null && $answer->selected_answer !== '') ? $answer->selected_answer : 'Omitted',
                'correctAnswer' => $this->reportService->correctAnswerFor($answer),
                'studentErrorType' => $review !== null ? ($review->student_error_type ?? '') : '',
                'studentNote' => $review !== null ? ($review->student_note ?? '') : '',
                'teacherOverride' => ($review !== null && $review->teacher_error_type) ? ($errorLabels[$review->teacher_error_type] ?? $review->teacher_error_type) : null,
                'reviewUrl' => route('student.scores.answers.review', [$userTest, $answer]),
                'reportUrl' => route('student.scores.show', $userTest),
                'forumDiscussUrl' => ScoreReportService::forumDiscussUrl(
                    $testTitle,
                    $sectionKey,
                    $module?->module_number,
                    $questionNumber,
                    $domainLabel
                ),
            ];
        });

        return view('student.scores.error-log', [
            'user' => $user,
            'entries' => $entries,
            'hasReviews' => true,
            'summary' => [
                'total' => $totalMistakes,
                'unresolved' => $unresolvedCount,
                'cleared' => $clearedCount,
                'classified' => $classifiedCount,
            ],
            'filters' => [
                'status' => $status,
                'section' => $section,
                'domain' => $domain,
                'error_type' => $errorType,
                'q' => $search,
            ],
            'availableDomains' => $availableDomains,
            'errorLabels' => $errorLabels,
        ]);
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
                        && Test::discoverableTo($authUser)->whereKey($preferredTest->id)->exists();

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

        $hasMorePaidTests = false;
        if (config('commerce.enabled') && ! $authUser->is_guest && $authUser->role === 'student') {
            $hasMorePaidTests = CommerceOffer::hasUnownedPaidOffers($authUser);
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
                'hasMorePaidTests' => $hasMorePaidTests,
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

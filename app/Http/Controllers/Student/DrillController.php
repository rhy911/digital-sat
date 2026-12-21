<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\CommerceOffer;
use App\Models\PracticeDrill;
use App\Models\Question;
use App\Models\Test;
use App\Models\User;
use App\Models\UserTestAnswer;
use App\Services\AttemptEngine;
use App\Services\ScoreReportService;
use App\Support\QuestionContentRenderer;
use App\Support\SatTaxonomy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DrillController extends Controller
{
    public function __construct(
        private readonly AttemptEngine $attemptEngine,
        private readonly ScoreReportService $reportService
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_if($user->is_guest, 403);

        $allMissedIds = $this->allMissedQuestionIds($user);
        $unresolvedMissedIds = $this->unresolvedMissedQuestionIds($user, $allMissedIds);

        $poolSummary = [
            'all' => $this->poolBuckets($this->entitledBankQuestionIds($user)),
            'missed' => $this->poolBuckets($unresolvedMissedIds),
        ];

        $availableDomains = collect(array_merge($poolSummary['all'], $poolSummary['missed']))
            ->pluck('domain')
            ->filter(fn (string $domain) => $domain !== '')
            ->unique()
            ->mapWithKeys(fn (string $key) => [$key => SatTaxonomy::domainLabel($key)])
            ->sort()
            ->all();

        $qSource = (string) $request->query('source', '');
        $qSection = (string) $request->query('section', '');
        $qDomain = (string) $request->query('domain', '');
        $qDiff = (string) $request->query('difficulty', '');
        $qCount = (int) $request->query('count', 10);

        $recentDrills = PracticeDrill::where('user_id', $user->id)
            ->latest('id')
            ->limit(12)
            ->get();

        return view('student.drills.index', [
            'user' => $user,
            'poolSummary' => $poolSummary,
            'hasClearedMistakes' => count($allMissedIds) > count($unresolvedMissedIds),
            'availableDomains' => $availableDomains,
            'recentDrills' => $recentDrills,
            'prefill' => [
                'source' => old('source', in_array($qSource, ['all', 'missed'], true) ? $qSource : 'all'),
                'section' => old('section', in_array($qSection, ['reading_writing', 'math'], true) ? $qSection : ''),
                'domain' => old('domain', array_key_exists($qDomain, $availableDomains) ? $qDomain : ''),
                'difficulty' => old('difficulty', in_array($qDiff, ['easy', 'medium', 'hard'], true) ? $qDiff : ''),
                'count' => (int) old('count', (string) (in_array($qCount, [5, 10, 15, 20], true) ? $qCount : 10)),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->is_guest, 403);

        $validated = $request->validate([
            'source' => ['required', Rule::in(['all', 'missed'])],
            'section' => ['nullable', Rule::in(['reading_writing', 'math'])],
            'domain' => ['nullable', 'string', 'max:100'],
            'difficulty' => ['nullable', Rule::in(['easy', 'medium', 'hard'])],
            'count' => ['required', 'integer', 'min:1', 'max:25'],
        ]);

        $candidateIds = $validated['source'] === 'missed'
            ? $this->unresolvedMissedQuestionIds($user)
            : $this->entitledBankQuestionIds($user);

        $query = Question::query()
            ->whereIn('id', $candidateIds)
            ->where('is_complete', true);

        if (! empty($validated['section'])) {
            $query->whereRaw('LOWER(section_type) = ?', [$validated['section']]);
        }
        if (! empty($validated['domain'])) {
            $query->where('skill_domain', $validated['domain']);
        }
        if (! empty($validated['difficulty'])) {
            $query->where('difficulty', $validated['difficulty']);
        }

        $selectedIds = $query
            ->inRandomOrder()
            ->limit((int) $validated['count'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($selectedIds === []) {
            return back()->withInput()->withErrors([
                'count' => 'No matching questions are available for these filters yet.',
            ]);
        }

        $drill = PracticeDrill::create([
            'user_id' => $user->id,
            'source' => $validated['source'],
            'section_type' => ($validated['section'] ?? '') ?: null,
            'filters' => [
                'domain' => ($validated['domain'] ?? '') ?: null,
                'difficulty' => ($validated['difficulty'] ?? '') ?: null,
            ],
            'question_ids' => $selectedIds,
            'answers' => [],
            'correct_count' => 0,
            'total_questions' => count($selectedIds),
            'status' => 'in_progress',
        ]);

        return redirect()->route('student.drills.show', $drill);
    }

    public function show(Request $request, PracticeDrill $practiceDrill): View
    {
        $user = $this->ownedDrill($request, $practiceDrill);

        $questionIds = array_values(array_map('intval', $practiceDrill->question_ids));
        $questionMap = $questionIds === []
            ? collect()
            : Question::with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation'])
                ->whereIn('id', $questionIds)
                ->get()
                ->keyBy('id');

        $savedAnswers = is_array($practiceDrill->answers) ? $practiceDrill->answers : [];
        $questions = [];
        foreach ($questionIds as $index => $questionId) {
            /** @var ?Question $question */
            $question = $questionMap->get($questionId);
            if (! $question) {
                continue;
            }

            $sectionKey = strtolower((string) $question->section_type) === 'math' ? 'math' : 'reading_writing';
            $domainLabel = SatTaxonomy::domainLabel((string) ($question->skill_domain ?? 'other'));
            $answerEntry = $savedAnswers[(string) $question->id] ?? ($savedAnswers[$question->id] ?? null);
            $revealResult = $answerEntry !== null || $practiceDrill->status === 'completed';
            $difficultyLabel = ucfirst(trim((string) ($question->difficulty ?? '')) ?: 'standard');

            $questions[] = [
                'id' => (int) $question->id,
                'number' => $index + 1,
                'question_type' => $question->question_type,
                'section_label' => $sectionKey === 'math' ? 'Math' : 'Reading & Writing',
                'domain_label' => $domainLabel,
                'difficulty' => $difficultyLabel,
                'passage_html' => $question->passage && trim((string) $question->passage->content) !== ''
                    ? QuestionContentRenderer::markdown($question->passage->content)
                    : null,
                'stem_html' => QuestionContentRenderer::markdown((string) $question->stem),
                'choices' => $question->question_type === Question::TYPE_MCQ
                    ? $question->answerChoices
                        ->sortBy('order')
                        ->map(fn ($choice) => [
                            'label' => $choice->label,
                            'content_html' => QuestionContentRenderer::markdown((string) $choice->content),
                        ])
                        ->values()
                        ->all()
                    : [],
                'forum_discuss_url' => ScoreReportService::forumDiscussUrl(
                    'Custom Drill',
                    $sectionKey,
                    null,
                    $index + 1,
                    $domainLabel
                ),
                'saved_answer' => $answerEntry !== null ? ($answerEntry['answer'] ?? null) : null,
                'result' => $revealResult ? [
                    'is_correct' => $answerEntry !== null && (bool) ($answerEntry['is_correct'] ?? false),
                    'selected_answer' => $answerEntry !== null ? ($answerEntry['answer'] ?? null) : null,
                    'correct_answer' => $this->reportService->correctAnswerForQuestion($question),
                    'explanation_html' => $this->explanationHtml($question),
                    'choice_rationales' => $this->reportService->choiceRationalesFor($question),
                ] : null,
            ];
        }

        return view('student.drills.show', [
            'user' => $user,
            'drill' => $practiceDrill,
            'questions' => $questions,
        ]);
    }

    public function answer(Request $request, PracticeDrill $practiceDrill): JsonResponse
    {
        $this->ownedDrill($request, $practiceDrill);

        $validated = $request->validate([
            'question_id' => ['required', 'integer'],
            'answer' => ['required', 'string', 'max:100'],
        ]);

        $questionId = (int) $validated['question_id'];
        $drillQuestionIds = array_map('intval', $practiceDrill->question_ids);
        abort_unless(in_array($questionId, $drillQuestionIds, true), 404);

        $question = Question::with(['answerChoices', 'sprCorrectAnswers', 'explanation'])->findOrFail($questionId);
        $submitted = trim((string) $validated['answer']);
        $isCorrect = $this->attemptEngine->checkAnswer($question, $submitted);

        $result = DB::transaction(function () use ($practiceDrill, $question, $submitted, $isCorrect): array {
            $lockedDrill = PracticeDrill::whereKey($practiceDrill->id)->lockForUpdate()->firstOrFail();
            abort_if($lockedDrill->status === 'completed', 409, 'This drill is already completed.');

            $answers = is_array($lockedDrill->answers) ? $lockedDrill->answers : [];
            $key = (string) $question->id;
            abort_if(array_key_exists($key, $answers) || array_key_exists($question->id, $answers), 409, 'This question has already been answered.');

            $answers[$key] = [
                'answer' => $submitted,
                'is_correct' => $isCorrect,
                'checked_at' => now()->toIso8601String(),
            ];

            $correctCount = collect($answers)->filter(fn ($entry) => ! empty($entry['is_correct']))->count();
            $lockedDrill->answers = $answers;
            $lockedDrill->correct_count = $correctCount;
            $lockedDrill->save();

            return ['answered_count' => count($answers), 'correct_count' => $correctCount, 'total_questions' => (int) $lockedDrill->total_questions];
        });

        return response()->json([
            'is_correct' => $isCorrect,
            'selected_answer' => $submitted,
            'correct_answer' => $this->reportService->correctAnswerForQuestion($question),
            'explanation_html' => $this->explanationHtml($question),
            'choice_rationales' => $this->reportService->choiceRationalesFor($question),
            'answered_count' => $result['answered_count'],
            'correct_count' => $result['correct_count'],
            'total_questions' => $result['total_questions'],
        ]);
    }

    public function complete(Request $request, PracticeDrill $practiceDrill): RedirectResponse
    {
        $this->ownedDrill($request, $practiceDrill);

        if ($practiceDrill->status !== 'completed') {
            $practiceDrill->status = 'completed';
            $practiceDrill->completed_at = now();
            $practiceDrill->save();
        }

        return redirect()->route('student.drills.show', $practiceDrill);
    }

    public function destroy(Request $request, PracticeDrill $practiceDrill): RedirectResponse
    {
        $this->ownedDrill($request, $practiceDrill);
        $practiceDrill->delete();

        return redirect()->route('student.drills.index')->with('status', 'Drill deleted.');
    }

    private function ownedDrill(Request $request, PracticeDrill $practiceDrill): User
    {
        $user = $request->user();
        abort_if($user->is_guest, 403);
        abort_unless((int) $practiceDrill->user_id === (int) $user->id, 403);

        return $user;
    }

    /** @return list<int> */
    private function entitledBankQuestionIds(User $user): array
    {
        $entitledTestIds = Test::query()
            ->leftJoin('test_families', 'test_families.id', '=', 'tests.test_family_id')
            ->where('tests.status', 'active')
            ->whereNull('tests.superseded_at')
            ->where('tests.title', '!=', 'Test Preview')
            ->where(function ($query): void {
                $query->whereNull('tests.test_family_id')
                    ->orWhere(function ($familyQuery): void {
                        $familyQuery->whereNotNull('tests.version_number')
                            ->where('test_families.is_published', true)
                            ->whereColumn('test_families.current_published_test_id', 'tests.id');
                    });
            })
            ->where(function ($query) use ($user): void {
                $query->visibleTo($user);
                if (config('commerce.enabled')) {
                    $query->orWhereIn('tests.id', CommerceOffer::unlimitedTestIds($user));
                }
            })
            ->pluck('tests.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($entitledTestIds === []) {
            return [];
        }

        return DB::table('module_questions as mq')
            ->join('modules as m', 'm.id', '=', 'mq.module_id')
            ->join('questions as q', 'q.id', '=', 'mq.question_id')
            ->leftJoin('section_modules as sm', 'sm.module_id', '=', 'm.id')
            ->join('sections as s', function ($join): void {
                $join->on('s.id', '=', 'm.section_id')
                    ->orOn('s.id', '=', 'sm.section_id');
            })
            ->whereIn('s.test_id', $entitledTestIds)
            ->whereNull('s.deleted_at')
            ->whereNull('m.deleted_at')
            ->whereNull('q.deleted_at')
            ->where('q.is_complete', true)
            ->distinct()
            ->pluck('q.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @return list<int> */
    private function allMissedQuestionIds(User $user): array
    {
        return UserTestAnswer::missedFor($user)
            ->join('questions as q', 'q.id', '=', 'user_test_answers.question_id')
            ->whereNull('q.deleted_at')
            ->where('q.is_complete', true)
            ->distinct()
            ->pluck('user_test_answers.question_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>|null  $allMissedIds
     * @return list<int>
     */
    private function unresolvedMissedQuestionIds(User $user, ?array $allMissedIds = null): array
    {
        $missedIds = $allMissedIds ?? $this->allMissedQuestionIds($user);

        return array_values(array_diff($missedIds, UserTestAnswer::clearedQuestionIds($user, $missedIds)));
    }

    /**
     * @param  list<int>  $questionIds
     * @return list<array{section: string, domain: string, difficulty: string, count: int}>
     */
    private function poolBuckets(array $questionIds): array
    {
        if ($questionIds === []) {
            return [];
        }

        return DB::table('questions')
            ->whereIn('id', $questionIds)
            ->whereNull('deleted_at')
            ->where('is_complete', true)
            ->selectRaw('LOWER(section_type) AS section_key, skill_domain, LOWER(difficulty) AS diff_key, COUNT(*) AS cnt')
            ->groupBy('section_key', 'skill_domain', 'diff_key')
            ->get()
            ->map(fn ($row) => [
                'section' => ((string) $row->section_key) === 'math' ? 'math' : 'reading_writing',
                'domain' => trim((string) ($row->skill_domain ?? '')),
                'difficulty' => in_array((string) $row->diff_key, ['easy', 'medium', 'hard'], true) ? (string) $row->diff_key : '',
                'count' => (int) $row->cnt,
            ])
            ->values()
            ->all();
    }

    private function explanationHtml(Question $question): ?string
    {
        $raw = $question->explanation?->explanation;

        return (is_string($raw) && trim($raw) !== '') ? QuestionContentRenderer::markdown($raw) : null;
    }
}

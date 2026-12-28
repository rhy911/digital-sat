<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Passage;
use App\Models\Question;
use App\Models\Section;
use App\Models\Test;
use App\Models\User;
use App\Services\BulkQuestionImportService;
use App\Services\TestManagementService;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Http\Requests\Admin\AttachQuestionRequest;
use App\Support\QuestionContentRenderer;
use App\Support\QuestionPreviewPresenter;
use App\Support\SatTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class QuestionController extends Controller
{
    private const QUESTIONS_TABLE_PER_PAGE = 30;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(200, max(5, (int) $request->input('per_page', self::QUESTIONS_TABLE_PER_PAGE)));
        $page = max(1, (int) $request->input('page', 1));

        $query = $this->filteredQuestionsQuery($request);
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $paginator->items(),
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
        ]);
    }

    /**
     * @return Builder<Question>
     */
    private function filteredQuestionsQuery(Request $request): Builder
    {
        $q = trim((string) $request->input('q', ''));
        $sectionType = $request->input('section_type');
        $moduleId = $request->input('module_id');
        $isComplete = $request->input('is_complete');
        $difficulty = $request->input('difficulty');
        $skillDomain = trim((string) $request->input('skill_domain', ''));
        $isPretest = $request->input('is_pretest');
        $questionType = $request->input('question_type');
        $showShared = $request->boolean('show_shared', false);

        $query = Question::visibleTo(auth()->user());
        if (auth()->user()->role === 'teacher' && ! $showShared && ! $moduleId) {
            $query->where('questions.created_by', auth()->id());
        }
        $query->select([
            'questions.id',
            'questions.section_type',
            'questions.question_type',
            'questions.stem',
            'questions.is_pretest',
            'questions.is_complete',
            'questions.skill_domain',
            'questions.skill_subdomain',
            'questions.difficulty',
            'questions.expected_time',
            'questions.calculator_allowed',
            'questions.external_id',
            'questions.irt_a',
            'questions.irt_b',
            'questions.irt_c',
            'questions.irt_calibration_status',
            'questions.created_by',
            'questions.passage_id',
        ]);

        $this->applySearchFilter($query, $q, 'questions.');

        if (in_array($sectionType, ['reading_writing', 'math'], true)) {
            $query->where('questions.section_type', $sectionType);
        }

        if (in_array($difficulty, ['easy', 'medium', 'hard'], true)) {
            $query->where('questions.difficulty', $difficulty);
        }

        if ($skillDomain !== '') {
            $query->where('questions.skill_domain', $skillDomain);
        }

        if (in_array($questionType, [Question::TYPE_MCQ, Question::TYPE_SPR], true)) {
            $query->where('questions.question_type', $questionType);
        }

        if ($isPretest === '0' || $isPretest === 'false') {
            $query->where('questions.is_pretest', false);
        } elseif ($isPretest === '1' || $isPretest === 'true') {
            $query->where('questions.is_pretest', true);
        }

        if ($isComplete === '0' || $isComplete === 'false') {
            $query->where('questions.is_complete', false);
        } elseif ($isComplete === '1' || $isComplete === 'true') {
            $query->where('questions.is_complete', true);
        }

        if ($moduleId && ctype_digit((string) $moduleId)) {
            $query->join('module_questions', 'questions.id', '=', 'module_questions.question_id')
                ->where('module_questions.module_id', (int) $moduleId)
                ->addSelect('module_questions.position as question_number')
                ->reorder('module_questions.position', 'asc');
        } else {
            $query->orderByRaw('CASE WHEN questions.created_by = ? THEN 0 ELSE 1 END ASC', [auth()->id()])
                ->orderByDesc('questions.id');
        }

        return $query;
    }

    /**
     * @param \Illuminate\Support\Collection<int, Question> $rows
     * @return array<int, array{value: string, text: string}>
     */
    private function formatQuestionSearchResults(\Illuminate\Support\Collection $rows): array
    {
        return $rows->map(fn (Question $row): array => [
            'value' => (string) $row->id,
            'text' => 'ID:'.$row->id.' - '.Str::limit(strip_tags((string) $row->stem), 50),
        ])->values()->all();
    }

    public function search(Request $request): JsonResponse
    {
        $id = $request->input('id');
        $q = trim((string) $request->input('q', ''));
        $limit = min(50, max(5, (int) $request->input('limit', 20)));

        $pinned = null;
        if ($id !== null && $id !== '' && ctype_digit((string) $id)) {
            $pinned = Question::visibleTo(auth()->user())->select(['id', 'stem'])->find((int) $id);
        }

        $query = Question::visibleTo(auth()->user())->select(['id', 'stem'])->orderByDesc('id');
        if ($pinned) {
            $query->where('id', '!=', $pinned->id);
        }

        $this->applySearchFilter($query, $q);

        $take = $limit - ($pinned ? 1 : 0);
        $rows = $query->limit($take)->get();

        $merged = collect();
        if ($pinned) {
            $merged->push($pinned);
        }
        $merged = $merged->concat($rows)->unique('id')->take($limit);

        return response()->json([
            'data' => $this->formatQuestionSearchResults($merged),
        ]);
    }

    /**
     * @param  Builder<Question>  $query
     */
    private function applySearchFilter(Builder $query, string $q, string $columnPrefix = ''): void
    {
        if ($q === '') {
            return;
        }

        $idQuery = ltrim($q, '#');
        if ($idQuery !== '' && ctype_digit($idQuery)) {
            $query->where($columnPrefix.'id', (int) $idQuery);

            return;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
        $query->where($columnPrefix.'stem', 'like', $like);
    }

    public function show(int|string $id): JsonResponse
    {
        $question = Question::visibleTo(auth()->user())->with(['passage', 'answerChoices', 'explanation', 'sprCorrectAnswers'])->findOrFail($id);
        return response()->json([
            'status' => 'success',
            'data' => $question,
        ]);
    }

    public function update(UpdateQuestionRequest $request, int|string $id, TestManagementService $testManagement): JsonResponse
    {
        $question = Question::with(['passage', 'answerChoices', 'explanation'])->findOrFail($id);

        if ($testManagement->hasImmutableContent($question)) {
            abort(422, 'Published or commercial questions cannot be edited directly.');
        }

        $validated = $request->validated();

        DB::transaction(function () use ($question, $validated, $testManagement) {
            $difficulty = array_key_exists('difficulty', $validated) ? $validated['difficulty'] : $question->difficulty;
            $skillDomain = array_key_exists('skill_domain', $validated) ? $validated['skill_domain'] : $question->skill_domain;
            $isComplete = ! empty($difficulty) && ! empty($skillDomain);

            $questionAttrs = [
                'stem' => $validated['stem'],
                'question_type' => $validated['question_type'],
                'difficulty' => $difficulty,
                'skill_domain' => $skillDomain,
                'skill_subdomain' => array_key_exists('skill_subdomain', $validated) ? $validated['skill_subdomain'] : $question->skill_subdomain,
                'spr_hint' => $validated['spr_hint'] ?? $question->spr_hint,
                'is_pretest' => $validated['is_pretest'] ?? $question->is_pretest,
                'calculator_allowed' => $validated['calculator_allowed'] ?? $question->calculator_allowed,
                'expected_time' => array_key_exists('expected_time', $validated) ? $validated['expected_time'] : $question->expected_time,
                'external_id' => array_key_exists('external_id', $validated) ? ($validated['external_id'] ?: null) : $question->external_id,
                'is_complete' => $isComplete,
            ] + array_intersect_key($validated, array_flip(['irt_a', 'irt_b', 'irt_c']));
            Question::syncProvisionalIrt($questionAttrs, $question);

            $question->update($questionAttrs);

            if ($question->section_type === Section::TYPE_RW && array_key_exists('passage_content', $validated)) {
                if ($question->passage_id && $question->passage) {
                    $passage = $question->passage->questions()->whereKeyNot($question->id)->exists()
                        ? $question->passage->replicate() : $question->passage;
                    $passage->fill(['content' => $validated['passage_content'] ?? ''])->save();
                    $question->update(['passage_id' => $passage->id]);
                } elseif (trim((string) $validated['passage_content']) !== '') {
                    $passage = Passage::create([
                        'content' => $validated['passage_content'],
                        'genre' => 'humanities',
                    ]);
                    $question->update(['passage_id' => $passage->id]);
                }
            }

            if ($validated['question_type'] === Question::TYPE_MCQ) {
                foreach ($validated['choices'] as $choiceData) {
                    $question->answerChoices()->updateOrCreate(
                        ['label' => $choiceData['label']],
                        [
                            'content' => $choiceData['content'],
                            'is_correct' => $choiceData['label'] === $validated['correct_choice'],
                            'order' => array_search($choiceData['label'], ['A', 'B', 'C', 'D']) + 1,
                        ]
                    );
                }
            } else {
                DB::table('spr_correct_answers')->where('question_id', $question->id)->delete();
                $answers = preg_split('/[,;|]/', (string) ($validated['spr_answers'] ?? ''));
                $answers = array_values(array_filter(array_map('trim', $answers ?: []), fn ($a) => $a !== ''));
                foreach ($answers as $ans) {
                    DB::table('spr_correct_answers')->insert([
                        'question_id' => $question->id,
                        'answer' => $ans,
                        'answer_type' => 'exact',
                        'created_at' => now(),
                    ]);
                }
            }

            $explanationFields = array_intersect_key($validated, array_flip([
                'explanation', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d', 'strategy_tip', 'common_mistakes',
            ]));
            if (! empty($explanationFields)) {
                if (array_key_exists('explanation', $explanationFields) && $explanationFields['explanation'] === null) {
                    $explanationFields['explanation'] = '';
                }
                $existingExp = $question->explanation;
                if ($existingExp) {
                    $existingExp->update($explanationFields);
                } else {
                    $explanationFields['explanation'] ??= '';
                    $question->explanation()->create($explanationFields);
                }
            }

            $testManagement->markQuestionTestsDirty($question);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Question updated successfully',
            'data' => $question->fresh(['passage', 'answerChoices', 'explanation', 'sprCorrectAnswers']),
        ]);
    }

    public function attach(AttachQuestionRequest $request, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validated();

        $module = Module::with(['section.test', 'sections.test'])->findOrFail($validated['module_id']);
        $attachedTests = $testManagement->attachedTestsForModule($module);
        if ($testManagement->hasImmutableContent($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($testManagement->hasArchivedTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Archived tests cannot be edited directly.'], 422);
        }

        $section = $testManagement->resolveModuleSection($module);

        $question = Question::visibleTo(auth()->user())->findOrFail($validated['question_id']);

        if ($section && $section->type !== $question->section_type) {
            return response()->json([
                'status' => 'error',
                'message' => 'Question section type does not match module section type.',
            ], 422);
        }

        if ($question->question_type === Question::TYPE_SPR && $section?->type !== Section::TYPE_MATH) {
            return response()->json([
                'status' => 'error',
                'message' => 'SPR questions are only allowed in Math modules.',
            ], 422);
        }

        $position = $validated['position'] ?? null;

        if ($module->questions()->where('question_id', $question->id)->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Question is already attached to this module.',
            ], 422);
        }

        $currentCount = $module->questions()->count();
        $warning = $testManagement->moduleCapacityWarning($module, $currentCount, $currentCount + 1);
        if ($warning !== null && $request->boolean('check_capacity') && ! $request->boolean('confirm_over_limit')) {
            return response()->json($testManagement->capacityConfirmationPayload([$warning]), 409);
        }

        return DB::transaction(function () use ($module, $question, $testManagement, &$position, $warning) {
            if ($module->questions()->where('question_id', $question->id)->lockForUpdate()->exists()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Question is already attached to this module.',
                ], 422);
            }

            $needsCopy = (int) $question->created_by !== (int) auth()->id()
                || DB::table('module_questions')->where('question_id', $question->id)->exists();
            $targetQuestionId = $needsCopy
                ? $testManagement->createEditableQuestionCopy($question, auth()->id())
                : $question->id;

            if (empty($position)) {
                $max = (int) DB::table('module_questions')->where('module_id', $module->id)->max('position');
                $position = $max + 1;
            } else {
                $testManagement->shiftModulePositions($module->id, (int) $position, 1);
            }

            $module->questions()->attach($targetQuestionId, ['position' => (int) $position]);

            $testManagement->markModuleTestDirty($module);

            return response()->json([
                'status' => 'success',
                'message' => $needsCopy
                    ? 'Copied question into module cleanly so edits stay isolated.'
                    : 'Question attached to module successfully (positions auto-shifted if needed).',
                'question_id' => $targetQuestionId,
                'copied' => $needsCopy,
                'capacity_warnings' => $warning ? [$warning] : [],
            ]);
        });
    }

    /** @param array<string, mixed> $payload */
    private function authorizeImportTarget(array $payload): void
    {
        if (! empty($payload['module_id'])) {
            $module = Module::findOrFail((int) $payload['module_id']);
            $this->authorize('update', $module);
        }
        if (! empty($payload['test_id'])) {
            $test = Test::findOrFail((int) $payload['test_id']);
            $this->authorize('update', $test);
        }
    }

    /** @param array<string, mixed> $result */
    private function formatPreviewResponse(array $result): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'items' => QuestionPreviewPresenter::decorate((array) ($result['items'] ?? [])),
                'module_id' => $result['module_id'] ?? null,
                'test_id' => $result['test_id'] ?? null,
                'target_scope' => $result['target_scope'] ?? 'module',
                'mode' => $result['mode'] ?? 'insert',
                'summary' => $result['summary'] ?? null,
                'preview_token' => $result['preview_token'] ?? null,
            ],
        ]);
    }

    /** @param array<string, mixed> $result */
    private function formatImportMessage(array $result): string
    {
        $created = count((array) ($result['created_ids'] ?? []));
        $updated = count((array) ($result['updated_ids'] ?? []));
        $removed = count((array) ($result['removed_ids'] ?? []));

        if ($updated === 0 && $removed === 0) {
            return count((array) ($result['question_ids'] ?? [])).' question(s) created.';
        }

        $parts = [];
        if ($created > 0) {
            $parts[] = "{$created} created";
        }
        if ($updated > 0) {
            $parts[] = "{$updated} updated";
        }
        if ($removed > 0) {
            $parts[] = "{$removed} removed";
        }

        return implode(', ', $parts).'.';
    }

    public function bulkPreview(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $payload = $bulkQuestionImport->buildPayloadFromRequest($request);
        $this->authorizeImportTarget($payload);

        $result = $bulkQuestionImport->preview($payload);

        return $this->formatPreviewResponse($result);
    }

    /**
     * Render question-content fragments through the same pipeline the test
     * engine uses, so the builder's live preview cannot drift from what
     * students will actually see.
     */
    public function renderPreview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fields' => 'required|array|max:16',
            'fields.*' => 'nullable|string|max:20000',
        ]);

        $rendered = [];
        foreach ($validated['fields'] as $key => $value) {
            $rendered[$key] = QuestionContentRenderer::markdown($value);
        }

        return response()->json(['status' => 'success', 'data' => ['fields' => $rendered]]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function importResultResponse(array $result, TestManagementService $testManagement): JsonResponse
    {
        if (! empty($result['requires_confirmation'])) {
            return response()->json(
                $testManagement->capacityConfirmationPayload($result['capacity_warnings'], $result['mode'] ?? null),
                409
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => $this->formatImportMessage($result),
            'data' => $result,
            'capacity_warnings' => $result['capacity_warnings'] ?? [],
        ], 201);
    }

    public function bulkStore(Request $request, BulkQuestionImportService $bulkQuestionImport, TestManagementService $testManagement): JsonResponse
    {
        $payload = $bulkQuestionImport->buildPayloadFromRequest($request);
        $this->authorizeImportTarget($payload);
        $result = $bulkQuestionImport->import($payload);

        return $this->importResultResponse($result, $testManagement);
    }

    /** @return array<string, mixed> */
    private function importTargetRules(bool $requireTarget = true): array
    {
        return [
            'module_id' => ($requireTarget ? 'required_without_all:test_id,create_new_test|' : '').'nullable|exists:modules,id',
            'test_id' => 'nullable|exists:tests,id',
            'create_new_test' => 'nullable|boolean',
            'new_test_title' => 'nullable|string|max:255',
            'new_test_type' => ['nullable', 'string', Rule::in([
                Test::TYPE_FULL,
                Test::TYPE_ADAPTIVE_FULL,
                Test::TYPE_SHORT,
                Test::TYPE_SECTION_ONLY,
                Test::TYPE_MODULE_ONLY,
                Test::TYPE_CUSTOM,
            ])],
            'mode' => 'nullable|in:insert,upsert,replace',
            'start_position' => 'nullable|integer|min:1',
            'check_capacity' => 'nullable|boolean',
            'confirm_over_limit' => 'nullable|boolean',
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function importTargetOptions(Request $request, array $validated): array
    {
        return array_filter([
            'module_id' => isset($validated['module_id']) ? (int) $validated['module_id'] : null,
            'test_id' => isset($validated['test_id']) ? (int) $validated['test_id'] : null,
            'create_new_test' => $request->boolean('create_new_test'),
            'new_test_title' => $validated['new_test_title'] ?? null,
            'new_test_type' => $validated['new_test_type'] ?? null,
            'mode' => (string) ($validated['mode'] ?? 'insert'),
            'start_position' => (int) ($validated['start_position'] ?? 1),
            'check_capacity' => $request->boolean('check_capacity'),
            'confirm_over_limit' => $request->boolean('confirm_over_limit'),
        ], fn ($v) => $v !== null && $v !== false);
    }

    public function bulkPreviewCsv(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $validated = $request->validate(['csv_file' => 'required|file|max:5120'] + $this->importTargetRules(false));
        $options = $this->importTargetOptions($request, $validated);
        $this->authorizeImportTarget($options);

        $mode = (string) ($options['mode'] ?? 'insert');
        $raw = (string) file_get_contents($request->file('csv_file')->getRealPath());
        $items = $bulkQuestionImport->parseCsvToItems($raw, true, $mode !== 'insert');

        if (! empty($options['module_id']) || ! empty($options['test_id']) || ! empty($options['create_new_test'])) {
            return $this->formatPreviewResponse($bulkQuestionImport->preview($options + ['items' => $items]));
        }

        return response()->json([
            'status' => 'success',
            'data' => ['items' => QuestionPreviewPresenter::decorate($items)],
        ]);
    }

    public function bulkStoreCsv(Request $request, BulkQuestionImportService $bulkQuestionImport, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'max:5120', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! $value instanceof \Illuminate\Http\UploadedFile) {
                    return;
                }
                if (! in_array(strtolower($value->getClientOriginalExtension()), ['csv', 'txt'], true)) {
                    $fail('The csv file must be a .csv or .txt file.');
                }
            }],
        ] + $this->importTargetRules());
        $options = $this->importTargetOptions($request, $validated);
        $this->authorizeImportTarget($options);

        $mode = (string) ($options['mode'] ?? 'insert');
        $payload = $bulkQuestionImport->parseCsvFileToPayload(
            $request->file('csv_file'),
            $options['module_id'] ?? null,
            (int) ($options['start_position'] ?? 1),
            $mode !== 'insert',
            $options
        );
        $result = $bulkQuestionImport->import($payload);

        return $this->importResultResponse($result, $testManagement);
    }

    public function bulkPreviewZip(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $validated = $request->validate(['zip_file' => 'required|file|mimes:zip|max:20480'] + $this->importTargetRules());
        $options = $this->importTargetOptions($request, $validated);
        $this->authorizeImportTarget($options);

        return $this->formatPreviewResponse($bulkQuestionImport->previewZipFile($request->file('zip_file'), $options));
    }

    public function serveZipPreviewMedia(string $token, string $filename, BulkQuestionImportService $bulkQuestionImport): Response
    {
        $bulkQuestionImport->cleanupExpiredPreviewMedia();
        $path = $bulkQuestionImport->resolveStagedPreviewMediaPath((int) auth()->id(), $token, $filename);
        abort_if($path === null || ! is_file($path), 404);

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            $svg = file_get_contents($path);
            abort_if($svg === false, 404);

            return response($svg, 200, [
                'Content-Type' => 'image/svg+xml; charset=utf-8',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=3600',
            ]);
        }

        return response()->file($path, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function bulkStoreZip(Request $request, BulkQuestionImportService $bulkQuestionImport, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate(['zip_file' => 'required|file|mimes:zip|max:20480'] + $this->importTargetRules());
        $options = $this->importTargetOptions($request, $validated);
        $this->authorizeImportTarget($options);

        try {
            $result = $bulkQuestionImport->importZipFile(
                $request->file('zip_file'),
                (int) ($options['module_id'] ?? 0),
                (int) ($options['start_position'] ?? 1),
                (string) ($options['mode'] ?? 'insert'),
                $options
            );

            return $this->importResultResponse($result, $testManagement);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('ZIP Import Failed', ['exception' => $e]);

            return response()->json([
                'status' => 'error',
                'message' => 'ZIP Import Failed due to a server error. Please check the ZIP file format.',
            ], 500);
        }
    }

    public function detach(Request $request, int|string $id, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'module_id' => ['required', 'integer', 'exists:modules,id'],
        ]);

        return $this->detachQuestions(
            (int) $validated['module_id'],
            [(int) $id],
            $testManagement,
            'Question detached from module.'
        );
    }

    public function batchDetach(Request $request, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'module_id' => ['required', 'integer', 'exists:modules,id'],
            'question_ids' => ['required', 'array', 'min:1', 'max:500'],
            'question_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        return $this->detachQuestions(
            (int) $validated['module_id'],
            array_map('intval', $validated['question_ids']),
            $testManagement
        );
    }

    /**
     * @param  list<int>  $questionIds
     */
    private function detachQuestions(
        int $moduleId,
        array $questionIds,
        TestManagementService $testManagement,
        ?string $customMessage = null
    ): JsonResponse {
        $module = Module::with(['section.test', 'sections.test'])->findOrFail($moduleId);
        $this->authorize('update', $module);
        $this->abortIfModuleReadOnly($module, $testManagement);

        $detached = 0;
        DB::transaction(function () use ($module, $questionIds, $testManagement, &$detached): void {
            $detached = DB::table('module_questions')
                ->where('module_id', $module->id)
                ->whereIn('question_id', $questionIds)
                ->delete();
            $testManagement->resequenceModuleQuestions($module->id);
            $testManagement->markModuleTestDirty($module);
        });

        return response()->json([
            'status' => 'success',
            'message' => $customMessage ?? "{$detached} question(s) detached from module.",
            'detached_count' => $detached,
        ]);
    }

    public function batchUpdate(Request $request, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'question_ids' => ['required', 'array', 'min:1', 'max:500'],
            'question_ids.*' => ['required', 'integer', 'distinct', 'exists:questions,id'],
            'difficulty' => ['sometimes', 'nullable', 'in:easy,medium,hard'],
            'skill_domain' => ['sometimes', 'nullable', 'string', Rule::in(SatTaxonomy::domains())],
            'skill_subdomain' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_pretest' => ['sometimes', 'nullable', 'boolean'],
            'calculator_allowed' => ['sometimes', 'nullable', 'boolean'],
            'expected_time' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'irt_a' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:10'],
            'irt_b' => ['sometimes', 'nullable', 'numeric', 'min:-6', 'max:6'],
            'irt_c' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1'],
        ]);

        $questions = Question::visibleTo($request->user())
            ->whereIn('id', $validated['question_ids'])
            ->get();

        if ($questions->count() !== count($validated['question_ids'])) {
            abort(404);
        }

        foreach ($questions as $q) {
            $this->authorize('update', $q);
            if ($testManagement->hasImmutableContent($q)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Question #{$q->id} belongs to immutable published or commercial content.",
                ], 422);
            }
            if (! empty($validated['skill_domain']) && ! SatTaxonomy::isValidDomain($validated['skill_domain'], $q->section_type)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Skill domain \"{$validated['skill_domain']}\" does not belong to section \"{$q->section_type}\" (Question #{$q->id}).",
                ], 422);
            }
            $effDomain = ! empty($validated['skill_domain']) ? (string) $validated['skill_domain'] : (string) $q->skill_domain;
            if (! empty($validated['skill_subdomain']) && ($effDomain === '' || ! SatTaxonomy::isValidSubdomain($effDomain, (string) $validated['skill_subdomain']))) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Subdomain \"{$validated['skill_subdomain']}\" does not belong to domain \"{$effDomain}\" (Question #{$q->id}).",
                ], 422);
            }
        }

        DB::transaction(function () use ($questions, $validated, $testManagement): void {
            foreach ($questions as $q) {
                $attrs = [];
                foreach (['difficulty', 'skill_domain', 'skill_subdomain', 'expected_time', 'irt_a', 'irt_b', 'irt_c'] as $col) {
                    if (array_key_exists($col, $validated) && $validated[$col] !== null && $validated[$col] !== '') {
                        $attrs[$col] = $validated[$col];
                    }
                }
                foreach (['is_pretest', 'calculator_allowed'] as $boolCol) {
                    if (array_key_exists($boolCol, $validated) && $validated[$boolCol] !== null) {
                        $attrs[$boolCol] = (bool) $validated[$boolCol];
                    }
                }
                if (array_key_exists('skill_domain', $validated) && ! empty($validated['skill_domain']) && ! array_key_exists('skill_subdomain', $validated) && $q->skill_subdomain && ! SatTaxonomy::isValidSubdomain($validated['skill_domain'], $q->skill_subdomain)) {
                    $attrs['skill_subdomain'] = null;
                }
                if (isset($attrs['difficulty']) || isset($attrs['skill_domain'])) {
                    $effDiff = $attrs['difficulty'] ?? $q->difficulty;
                    $effDom = $attrs['skill_domain'] ?? $q->skill_domain;
                    $attrs['is_complete'] = ! empty($effDiff) && ! empty($effDom);
                }

                Question::syncProvisionalIrt($attrs, $q);

                if ($attrs !== []) {
                    $q->update($attrs);
                    $testManagement->markQuestionTestsDirty($q);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $questions->count().' question(s) updated.',
            'updated_count' => $questions->count(),
        ]);
    }

    public function batchDestroy(Request $request, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'question_ids' => ['required', 'array', 'min:1', 'max:500'],
            'question_ids.*' => ['required', 'integer', 'distinct', 'exists:questions,id'],
            'force' => ['nullable', 'boolean'],
            'force_delete_attempts' => ['nullable', 'boolean'],
        ]);

        $force = $request->boolean('force') || $request->boolean('force_delete_attempts');
        $user = $request->user();
        $isAdmin = $user && $user->role === 'admin';
        if ($force && ! $isAdmin) {
            abort(403, 'Only administrators can force-delete questions.');
        }

        $questions = Question::visibleTo($user)
            ->whereIn('id', $validated['question_ids'])
            ->get();

        if ($questions->count() !== count($validated['question_ids'])) {
            abort(404);
        }

        foreach ($questions as $q) {
            $this->authorize('delete', $q);
        }

        $deletedCount = 0;
        $blocked = [];
        $anyCanForce = false;

        foreach ($questions as $q) {
            $outcome = $this->deleteSingleQuestion($q, $user, $force, $testManagement);
            if ($outcome['ok']) {
                $deletedCount++;
            } else {
                if (! empty($outcome['payload']['can_force'])) {
                    $anyCanForce = true;
                }
                $blocked[] = [
                    'id' => $q->id,
                    'message' => "Question #{$q->id}: ".(string) ($outcome['payload']['message'] ?? 'Blocked'),
                ];
            }
        }

        if ($deletedCount === 0 && $blocked !== []) {
            return response()->json([
                'status' => 'error',
                'can_force' => $anyCanForce,
                'has_blockers' => true,
                'message' => $blocked[0]['message'],
                'blocked' => $blocked,
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$deletedCount} question(s) moved to Recycle Bin.".(count($blocked) > 0 ? ' '.count($blocked).' skipped.' : ''),
            'deleted_count' => $deletedCount,
            'blocked' => $blocked,
        ]);
    }

    public function batchAttach(Request $request, TestManagementService $testManagement): JsonResponse
    {
        $validated = $request->validate([
            'module_id' => ['required', 'integer', 'exists:modules,id'],
            'question_ids' => ['required', 'array', 'min:1', 'max:500'],
            'question_ids.*' => ['required', 'integer', 'distinct', 'exists:questions,id'],
            'action' => ['nullable', 'string', 'in:attach,move'],
            'source_module_id' => ['required_if:action,move', 'nullable', 'integer', 'exists:modules,id'],
        ]);

        $action = (string) ($validated['action'] ?? 'attach');
        $targetModule = Module::with(['section.test', 'sections.test'])->findOrFail((int) $validated['module_id']);
        $this->authorize('update', $targetModule);
        $this->abortIfModuleReadOnly($targetModule, $testManagement);

        $sourceModule = null;
        $sourceMemberLookup = [];
        if ($action === 'move') {
            $sourceModule = Module::with(['section.test', 'sections.test'])->findOrFail((int) $validated['source_module_id']);
            if ($sourceModule->id === $targetModule->id) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Source and destination modules must be different.',
                ], 422);
            }
            $this->authorize('update', $sourceModule);
            $this->abortIfModuleReadOnly($sourceModule, $testManagement);
            $sourceMemberLookup = array_flip(
                DB::table('module_questions')
                    ->where('module_id', $sourceModule->id)
                    ->pluck('question_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all()
            );
        }

        $targetSectionType = $testManagement->resolveModuleSection($targetModule)?->type;
        $questions = Question::visibleTo($request->user())
            ->whereIn('id', $validated['question_ids'])
            ->get()
            ->keyBy('id');

        foreach ($validated['question_ids'] as $qid) {
            $q = $questions->get((int) $qid);
            if (! $q) {
                abort(404);
            }
            if ($action === 'move' && ! isset($sourceMemberLookup[$q->id])) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Question #{$q->id} is not attached to the selected source module.",
                ], 422);
            }
            if ($targetSectionType && $q->section_type !== $targetSectionType) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Question #{$q->id} ({$q->section_type}) does not match destination module section ({$targetSectionType}).",
                ], 422);
            }
            if ($q->question_type === Question::TYPE_SPR && $targetSectionType !== Section::TYPE_MATH) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Question #{$q->id} is SPR and only allowed in Math modules.",
                ], 422);
            }
        }

        $existingTargetIds = DB::table('module_questions')
            ->where('module_id', $targetModule->id)
            ->pluck('question_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $existingLookup = array_flip($existingTargetIds);
        $netAddCount = count(array_filter(
            $validated['question_ids'],
            fn ($qid): bool => ! isset($existingLookup[(int) $qid])
        ));
        $currentCount = count($existingTargetIds);
        $warning = $netAddCount > 0
            ? $testManagement->moduleCapacityWarning($targetModule, $currentCount, $currentCount + $netAddCount)
            : null;

        if ($warning !== null && $request->boolean('check_capacity') && ! $request->boolean('confirm_over_limit')) {
            return response()->json($testManagement->capacityConfirmationPayload([$warning]), 409);
        }

        $attachedCount = 0;
        $skippedCount = 0;

        DB::transaction(function () use ($validated, $questions, $targetModule, $sourceModule, $action, $testManagement, &$attachedCount, &$skippedCount): void {
            $nextPos = ((int) DB::table('module_questions')->where('module_id', $targetModule->id)->max('position')) + 1;

            foreach ($validated['question_ids'] as $qid) {
                /** @var Question $q */
                $q = $questions->get((int) $qid);

                if (DB::table('module_questions')->where('module_id', $targetModule->id)->where('question_id', $q->id)->exists()) {
                    $skippedCount++;
                    continue;
                }

                $moduleRefs = DB::table('module_questions')->where('question_id', $q->id)->count();
                $canDirectMove = $action === 'move'
                    && $sourceModule !== null
                    && (int) $q->created_by === (int) auth()->id()
                    && $moduleRefs <= 1;
                $needsCopy = ! $canDirectMove && ((int) $q->created_by !== (int) auth()->id() || $moduleRefs > 0);
                $targetId = $needsCopy ? $testManagement->createEditableQuestionCopy($q, auth()->id()) : $q->id;

                if ($action === 'move' && $sourceModule !== null) {
                    DB::table('module_questions')
                        ->where('module_id', $sourceModule->id)
                        ->where('question_id', $q->id)
                        ->delete();
                }

                $targetModule->questions()->attach($targetId, ['position' => $nextPos++]);
                $attachedCount++;
            }

            if ($attachedCount > 0) {
                if ($sourceModule !== null) {
                    $testManagement->resequenceModuleQuestions($sourceModule->id);
                    $testManagement->markModuleTestDirty($sourceModule);
                }
                $testManagement->markModuleTestDirty($targetModule);
            }
        });

        $verb = $action === 'move' ? 'moved' : 'attached';

        return response()->json([
            'status' => 'success',
            'message' => "{$attachedCount} question(s) {$verb}.".($skippedCount > 0 ? " {$skippedCount} already present skipped." : ''),
            'attached_count' => $attachedCount,
            'skipped_count' => $skippedCount,
            'capacity_warnings' => $warning ? [$warning] : [],
        ]);
    }

    public function export(Request $request, BulkQuestionImportService $bulkQuestionImport): Response
    {
        $validated = $request->validate([
            'format' => ['nullable', 'string', 'in:json,csv,zip'],
            'ids' => ['nullable'],
        ]);

        $ids = [];
        if ($request->has('ids')) {
            $rawIds = $request->input('ids');
            $rawList = is_array($rawIds) ? $rawIds : explode(',', (string) $rawIds);
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawList), fn (int $v) => $v > 0)));
        }

        $query = $this->filteredQuestionsQuery($request)
            ->with(['passage', 'answerChoices', 'sprCorrectAnswers', 'explanation']);

        if ($ids !== []) {
            $query->whereIn('questions.id', $ids);
        } else {
            $query->limit(2000);
        }

        $bundle = $bulkQuestionImport->exportQuestions($query->get(), (string) ($validated['format'] ?? 'json'));

        return $bulkQuestionImport->toDownloadResponse($bundle);
    }

    private function abortIfModuleReadOnly(Module $module, TestManagementService $testManagement): void
    {
        $attachedTests = $testManagement->attachedTestsForModule($module);
        if ($testManagement->hasImmutableContent($attachedTests)) {
            abort(422, 'Published versions are immutable.');
        }
        if ($testManagement->hasArchivedTest($attachedTests)) {
            abort(422, 'Archived tests cannot be edited directly.');
        }
    }

    public function destroy(Request $request, int|string $id, TestManagementService $testManagement): JsonResponse
    {
        // Scope to visibleTo BEFORE findOrFail to prevent ID enumeration via 403 vs 404.
        $question = Question::visibleTo(auth()->user())->findOrFail($id);
        $this->authorize('delete', $question);

        $force = $request->boolean('force', false) || $request->boolean('force_delete_attempts', false);
        $outcome = $this->deleteSingleQuestion($question, auth()->user(), $force, $testManagement);

        return response()->json($outcome['payload'], $outcome['status']);
    }

    /**
     * Soft-delete a question after verifying snapshot/attempt safety.
     * Preserves user_test_answers at all times for historical score integrity.
     *
     * @return array{ok: bool, status: int, payload: array<string, mixed>}
     */
    protected function deleteSingleQuestion(Question $question, ?User $user, bool $force, TestManagementService $testManagement): array
    {
        $isAdmin = $user && $user->role === 'admin';
        $question->loadMissing('modules.section.test', 'modules.sections.test');
        $moduleIds = $question->modules->pluck('id')->unique()->values();

        if ($testManagement->hasImmutableContent($question)) {
            return [
                'ok' => false,
                'status' => 422,
                'payload' => [
                    'status' => 'error',
                    'message' => 'Published or commercial questions cannot be deleted.',
                ],
            ];
        }

        $attemptCount = DB::table('user_test_answers')->where('question_id', $question->id)->count();
        if ($attemptCount > 0 && ! $force) {
            return [
                'ok' => false,
                'status' => 422,
                'payload' => [
                    'status' => 'error',
                    'can_force' => $isAdmin,
                    'has_blockers' => true,
                    'message' => "Question is used by {$attemptCount} student attempt(s).".($isAdmin ? ' Force delete to detach and move to Recycle Bin while preserving student answer history?' : ''),
                ],
            ];
        }

        if ($attemptCount > 0 && ! $isAdmin) {
            abort(403, 'Only administrators can force-delete questions.');
        }

        DB::transaction(function () use ($question, $moduleIds, $testManagement): void {
            if ($moduleIds->isNotEmpty()) {
                $testManagement->markQuestionTestsDirty($question);
                DB::table('module_questions')->where('question_id', $question->id)->delete();
                foreach ($moduleIds->unique() as $moduleId) {
                    $testManagement->resequenceModuleQuestions((int) $moduleId);
                }
            }
            $question->delete();
        });

        return [
            'ok' => true,
            'status' => 200,
            'payload' => [
                'status' => 'success',
                'message' => $force ? 'Question detached and moved to Recycle Bin.' : 'Question moved to Recycle Bin.',
            ],
        ];
    }
}


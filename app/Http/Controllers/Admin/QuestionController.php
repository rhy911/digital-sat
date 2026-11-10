<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Module;
use App\Models\Section;
use App\Services\BulkQuestionImportService;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Http\Requests\Admin\AttachQuestionRequest;
use App\Support\QuestionContentRenderer;
use App\Support\QuestionPreviewPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class QuestionController extends Controller
{
    private const QUESTIONS_TABLE_PER_PAGE = 30;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->input('per_page', self::QUESTIONS_TABLE_PER_PAGE)));
        $page = max(1, (int) $request->input('page', 1));
        $q = trim((string) $request->input('q', ''));
        $sectionType = $request->input('section_type');
        $moduleId = $request->input('module_id');
        $isComplete = $request->input('is_complete');

        $showShared = $request->boolean('show_shared', false);

        $query = Question::visibleTo(auth()->user());
        if (auth()->user()->role === 'teacher' && !$showShared && !$moduleId) {
            $query->where('questions.created_by', auth()->id());
        }
        $query->select(['questions.id', 'questions.section_type', 'questions.stem', 'questions.is_pretest', 'questions.is_complete', 'questions.skill_domain', 'questions.difficulty', 'questions.created_by']);

        if ($q !== '') {
            if (ctype_digit($q)) {
                $query->where('questions.id', (int) $q);
            } else {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where('questions.stem', 'like', $like);
            }
        }

        if (in_array($sectionType, ['reading_writing', 'math'], true)) {
            $query->where('questions.section_type', $sectionType);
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

        if ($q !== '') {
            if (ctype_digit($q)) {
                $query->where('id', (int) $q);
            } else {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where('stem', 'like', $like);
            }
        }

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

    public function show(int|string $id): JsonResponse
    {
        $question = Question::visibleTo(auth()->user())->with(['passage', 'answerChoices', 'explanation', 'sprCorrectAnswers'])->findOrFail($id);
        return response()->json([
            'status' => 'success',
            'data' => $question,
        ]);
    }

    public function update(UpdateQuestionRequest $request, int|string $id): JsonResponse
    {
        $question = Question::with(['passage', 'answerChoices', 'explanation'])->findOrFail($id);

        if ($question->is_snapshot) {
            abort(422, 'Published question snapshots cannot be edited directly.');
        }

        $validated = $request->validated();

        DB::transaction(function () use ($question, $validated) {
            $difficulty = array_key_exists('difficulty', $validated) ? $validated['difficulty'] : $question->difficulty;
            $skillDomain = array_key_exists('skill_domain', $validated) ? $validated['skill_domain'] : $question->skill_domain;
            $isComplete = ! empty($difficulty) && ! empty($skillDomain);

            $question->update([
                'stem' => $validated['stem'],
                'question_type' => $validated['question_type'],
                'difficulty' => $difficulty,
                'skill_domain' => $skillDomain,
                'skill_subdomain' => $validated['skill_subdomain'] ?? $question->skill_subdomain,
                'spr_hint' => $validated['spr_hint'] ?? $question->spr_hint,
                'is_pretest' => $validated['is_pretest'] ?? $question->is_pretest,
                'calculator_allowed' => $validated['calculator_allowed'] ?? $question->calculator_allowed,
                'expected_time' => array_key_exists('expected_time', $validated) ? $validated['expected_time'] : $question->expected_time,
                'is_complete' => $isComplete,
            ]);

            if ($question->section_type === Section::TYPE_RW && $question->passage_id && isset($validated['passage_content'])) {
                $question->passage->update([
                    'content' => $validated['passage_content']
                ]);
            }

            if ($validated['question_type'] === Question::TYPE_MCQ) {
                foreach ($validated['choices'] as $choiceData) {
                    $question->answerChoices()->updateOrCreate(
                        ['label' => $choiceData['label']],
                        [
                            'content' => $choiceData['content'],
                            'is_correct' => $choiceData['label'] === $validated['correct_choice'],
                            'order' => array_search($choiceData['label'], ['A', 'B', 'C', 'D']) + 1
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
                $existingExp = $question->explanation;
                if ($existingExp) {
                    $existingExp->update($explanationFields);
                } else {
                    $question->explanation()->create($explanationFields);
                }
            }

            // Mark affected drafts with has_unpublished_changes = true
            $moduleIds = DB::table('module_questions')->where('question_id', $question->id)->pluck('module_id');
            if ($moduleIds->isNotEmpty()) {
                $sectionIds = DB::table('modules')->whereIn('id', $moduleIds)->pluck('section_id')
                    ->merge(DB::table('section_modules')->whereIn('module_id', $moduleIds)->pluck('section_id'))
                    ->unique();
                $testIds = DB::table('sections')->whereIn('id', $sectionIds)->pluck('test_id')->unique();
                if ($testIds->isNotEmpty()) {
                    \App\Models\Test::whereIn('id', $testIds)->whereNull('version_number')->update(['has_unpublished_changes' => true]);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Question updated successfully',
            'data' => $question->fresh(['passage', 'answerChoices', 'explanation', 'sprCorrectAnswers']),
        ]);
    }

    public function attach(AttachQuestionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $module = Module::with('section.test')->findOrFail($validated['module_id']);
        $section = $module->section;
        $test = $section?->test;

        if ($test && $test->version_number !== null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Published versions are immutable.',
            ], 422);
        }

        if ($test && $test->family && $test->family->is_published) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unpublish the test before modifying its content.',
            ], 422);
        }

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

        return DB::transaction(function () use ($module, $question, $test, &$position) {
            if ($module->questions()->where('question_id', $question->id)->lockForUpdate()->exists()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Question is already attached to this module.',
                ], 422);
            }

            if (empty($position)) {
                $max = (int) DB::table('module_questions')->where('module_id', $module->id)->max('position');
                $position = $max + 1;
            }

            DB::table('module_questions')
                ->where('module_id', $module->id)
                ->where('position', '>=', $position)
                ->increment('position');

            $module->questions()->attach($question->id, ['position' => $position]);

            if ($test) {
                $test->update(['has_unpublished_changes' => true]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Question attached to module successfully (positions auto-shifted if needed).',
            ]);
        });
    }

    public function bulkPreview(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $payload = $bulkQuestionImport->buildPayloadFromRequest($request);
        if (!empty($payload['module_id'])) {
            $module = Module::findOrFail($payload['module_id']);
            $this->authorize('update', $module);
        }
        try {
            $validated = $bulkQuestionImport->validate($payload);
            $items = $validated['items'] ?? [];
            foreach ($items as &$item) {
                $item['errors'] = [];
            }
            return response()->json(['status' => 'success', 'data' => ['items' => QuestionPreviewPresenter::decorate($items), 'module_id' => $validated['module_id'] ?? null]]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $items = $payload['items'] ?? [];
            $errors = $e->errors();
            foreach ($items as $index => &$item) {
                $item['errors'] = $item['errors'] ?? [];
                $prefix = "items.{$index}.";
                foreach ($errors as $key => $messages) {
                    if (str_starts_with($key, $prefix)) {
                        foreach ($messages as $msg) {
                            $item['errors'][] = $msg;
                        }
                    }
                }
            }
            return response()->json(['status' => 'success', 'data' => ['items' => QuestionPreviewPresenter::decorate($items), 'module_id' => $payload['module_id'] ?? null]]);
        }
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

    public function bulkStore(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $payload = $bulkQuestionImport->buildPayloadFromRequest($request);
        if (!empty($payload['module_id'])) {
            $module = Module::findOrFail($payload['module_id']);
            $this->authorize('update', $module);
        }
        $result = $bulkQuestionImport->import($payload);
        return response()->json(['status' => 'success', 'message' => count($result['question_ids']).' question(s) created.', 'data' => $result], 201);
    }

    public function bulkPreviewCsv(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $request->validate(['csv_file' => 'required|file|max:5120', 'module_id' => 'nullable|exists:modules,id']);
        $file = $request->file('csv_file');
        $raw = (string) file_get_contents($file->getRealPath());
        $items = $bulkQuestionImport->parseCsvToItems($raw, true);
        $moduleId = $request->input('module_id');
        if ($moduleId) {
            $module = Module::findOrFail($moduleId);
            $this->authorize('update', $module);
            try {
                $validated = $bulkQuestionImport->validate(['module_id' => $moduleId, 'start_position' => 1, 'items' => $items]);
                $items = $validated['items'] ?? [];
                foreach ($items as &$item) {
                    $item['errors'] = $item['errors'] ?? [];
                }
            } catch (\Illuminate\Validation\ValidationException $e) {
                $errors = $e->errors();
                foreach ($items as $index => &$item) {
                    $item['errors'] = $item['errors'] ?? [];
                    $prefix = "items.{$index}.";
                    foreach ($errors as $key => $messages) {
                        if (str_starts_with($key, $prefix)) {
                            foreach ($messages as $msg) {
                                $item['errors'][] = $msg;
                            }
                        }
                    }
                }
            }
        }
        return response()->json(['status' => 'success', 'data' => ['items' => QuestionPreviewPresenter::decorate($items)]]);
    }

    public function bulkStoreCsv(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'max:5120', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! $value instanceof \Illuminate\Http\UploadedFile) {
                    return;
                }
                $ext = strtolower($value->getClientOriginalExtension());
                if (! in_array($ext, ['csv', 'txt'], true)) {
                    $fail('The csv file must be a .csv or .txt file.');
                }
            }],
            'module_id' => 'required|exists:modules,id',
            'start_position' => 'required|integer|min:1',
        ]);

        $module = Module::findOrFail($validated['module_id']);
        $this->authorize('update', $module);

        $payload = $bulkQuestionImport->parseCsvFileToPayload(
            $request->file('csv_file'),
            (int) $validated['module_id'],
            (int) $validated['start_position']
        );
        $result = $bulkQuestionImport->import($payload);
        return response()->json(['status' => 'success', 'message' => count($result['question_ids']).' question(s) created.', 'data' => $result], 201);
    }

    public function bulkStoreZip(Request $request, BulkQuestionImportService $bulkQuestionImport): JsonResponse
    {
        $validated = $request->validate([
            'zip_file' => 'required|file|mimes:zip|max:20480',
            'module_id' => 'required|exists:modules,id',
            'start_position' => 'nullable|integer|min:1',
        ]);

        $module = Module::findOrFail($validated['module_id']);
        $this->authorize('update', $module);

        try {
            $result = $bulkQuestionImport->importZipFile(
                $request->file('zip_file'),
                (int) $validated['module_id'],
                (int) ($validated['start_position'] ?? 1)
            );
            return response()->json([
                'status' => 'success',
                'message' => count($result['question_ids']).' question(s) created.',
                'data' => $result
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('ZIP Import Failed', ['exception' => $e]);
            return response()->json([
                'status' => 'error',
                'message' => 'ZIP Import Failed due to a server error. Please check the ZIP file format.'
            ], 500);
        }
    }

    public function destroy(Request $request, int|string $id): \Illuminate\Http\JsonResponse
    {
        // Scope to visibleTo BEFORE findOrFail to prevent ID enumeration via 403 vs 404.
        $question = Question::visibleTo(auth()->user())->findOrFail($id);
        $this->authorize('delete', $question);

        $force = $request->boolean('force', false) || $request->boolean('force_delete_attempts', false);
        $user = auth()->user();
        $isAdmin = $user && $user->role === 'admin';

        $moduleCount = DB::table('module_questions')->where('question_id', $question->id)->count();
        $attemptCount = DB::table('user_test_answers')->where('question_id', $question->id)->count();

        if (($moduleCount > 0 || $attemptCount > 0) && ! $force) {
            $blockers = [];
            if ($moduleCount > 0) {
                $blockers[] = "$moduleCount module(s)";
            }
            if ($attemptCount > 0) {
                $blockers[] = "$attemptCount student attempt(s)";
            }
            $msg = 'Question is used by ' . implode(' and ', $blockers) . '.';

            return response()->json([
                'status' => 'error',
                'can_force' => $isAdmin,
                'has_blockers' => true,
                'message' => $msg . ($isAdmin ? ' Force delete to detach and delete?' : ' Remove from modules first.'),
            ], 422);
        }

        if ($force) {
            if (! $isAdmin) {
                abort(403, 'Only administrators can force-delete questions.');
            }

            DB::transaction(function () use ($question) {
                DB::table('module_questions')->where('question_id', $question->id)->delete();
                DB::table('user_test_answers')->where('question_id', $question->id)->delete();
                $question->delete();
            });

            return response()->json(['status' => 'success', 'message' => 'Question force-deleted and detached.']);
        }

        $question->delete();

        return response()->json(['status' => 'success', 'message' => 'Question deleted.']);
    }
}


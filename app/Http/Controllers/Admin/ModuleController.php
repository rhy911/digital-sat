<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreModuleRequest;
use App\Http\Requests\Admin\UpdateModuleRequest;
use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Services\BulkQuestionImportService;
use App\Services\TestManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ModuleController extends Controller
{
    protected TestManagementService $testManagement;

    public function __construct(TestManagementService $testManagement)
    {
        $this->testManagement = $testManagement;
    }

    public function store(StoreModuleRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if (empty($validated['section_id']) && ! empty($validated['test_id']) && ! empty($validated['section_type'])) {
            $test = Test::with('family')->findOrFail($validated['test_id']);
            if (auth()->user()->role === 'teacher' && $test->created_by !== auth()->id()) {
                abort(403, 'Unauthorized. You do not own the parent test.');
            }
            if ($test->version_number !== null) {
                return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
            }
            if ($test->status === 'archived') {
                return response()->json(['status' => 'error', 'message' => 'Archived tests cannot be edited directly.'], 422);
            }

            $section = Section::firstOrCreate([
                'test_id' => $validated['test_id'],
                'type' => $validated['section_type'],
            ], [
                'name' => $validated['section_type'] === Section::TYPE_RW ? 'Reading and Writing' : 'Math',
                'order' => $validated['section_type'] === Section::TYPE_RW ? 1 : 2,
                'created_by' => auth()->id(),
                'is_public' => $request->boolean('is_public', false),
            ]);
            $validated['section_id'] = $section->id;
        }

        if (! empty($validated['section_id'])) {
            $section = Section::with('test')->findOrFail($validated['section_id']);
            if (auth()->user()->role === 'teacher' && $section->created_by !== auth()->id()) {
                abort(403, 'Unauthorized. You do not own the parent section.');
            }

            $test = $section->test;
            if ($test && $test->version_number !== null) {
                return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
            }
            if ($test && $test->status === 'archived') {
                return response()->json(['status' => 'error', 'message' => 'Archived tests cannot be edited directly.'], 422);
            }

            $baseOrder = (($section->order - 1) * 2) + (int) $validated['module_number'];
            $existingMax = Module::where('section_id', $section->id)
                ->where('module_number', $validated['module_number'])
                ->max('order');
            $validated['order'] = $existingMax !== null ? ((int) $existingMax + 1) : $baseOrder;
        } else {
            $validated['order'] = 1;
        }

        if (empty($validated['key'])) {
            $validated['key'] = 'MOD_'.strtoupper(Str::random(8));
        }

        $validated['created_by'] = auth()->id();
        $validated['is_public'] = $request->boolean('is_public', false);
        $module = Module::create($validated);

        if (! empty($validated['section_id'])) {
            $module->sections()->syncWithoutDetaching([$validated['section_id']]);

            if ($module->section && $module->section->test) {
                $module->section->test->refreshTotalDuration();
                $this->testManagement->markDraftDirty($module->section->test);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Module created successfully',
            'data' => $module,
        ], 201);
    }

    public function update(UpdateModuleRequest $request, int|string $id): JsonResponse
    {
        $module = Module::with(['section.test.family', 'sections.test.family'])->findOrFail($id);
        $this->authorize('update', $module);

        $attachedTests = $this->testManagement->attachedTestsForModule($module);
        if ($this->testManagement->hasPublishedSnapshotTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($this->testManagement->hasArchivedTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Archived tests cannot be edited directly.'], 422);
        }

        $validated = $request->validated();
        $warning = null;
        if (isset($validated['total_questions'])) {
            $currentCount = $module->questions()->count();
            $warning = $this->testManagement->moduleCapacityWarning(
                $module,
                $currentCount,
                $currentCount,
                (int) $validated['total_questions']
            );
            if ($warning !== null && $request->boolean('check_capacity') && ! $request->boolean('confirm_over_limit')) {
                return response()->json($this->testManagement->capacityConfirmationPayload([$warning]), 409);
            }
        }

        if (isset($validated['is_public'])) {
            $validated['is_public'] = filter_var($validated['is_public'], FILTER_VALIDATE_BOOLEAN);
        }
        $module->update($validated);

        foreach ($attachedTests as $attachedTest) {
            $attachedTest->refreshTotalDuration();
            $this->testManagement->markDraftDirty($attachedTest);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Module updated successfully',
            'data' => $module,
            'capacity_warnings' => $warning ? [$warning] : [],
        ]);
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $module = Module::with(['section.test.family', 'sections.test.family'])->findOrFail($id);
        $this->authorize('delete', $module);

        $attachedTests = $this->testManagement->attachedTestsForModule($module);
        if ($this->testManagement->hasPublishedSnapshotTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }

        try {
            $this->testManagement->deleteModule((int) $id, $request->boolean('delete_children'));

            foreach ($attachedTests as $attachedTest) {
                $this->testManagement->markDraftDirty($attachedTest);
            }

            return response()->json(['status' => 'success', 'message' => 'Module deleted.']);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Failed to delete module', ['exception' => $e]);

            return response()->json(['status' => 'error', 'message' => 'Failed to delete module. Please try again or contact support.'], 500);
        }
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $sectionId = $request->input('section_id');
        $perPage = min(50, max(5, (int) $request->input('limit', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = Module::visibleTo($request->user())
            ->whereHas('section.test', fn ($t) => $t->where('title', '!=', 'Test Preview')->whereNull('version_number'))
            ->with('section:id,name,type')
            ->latest('id');

        if ($sectionId && ctype_digit((string) $sectionId)) {
            $query->where('section_id', (int) $sectionId);
        }

        if ($q !== '') {
            if (ctype_digit($q)) {
                $query->where('id', (int) $q);
            } else {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where('key', 'like', $like);
            }
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function reorderQuestions(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $module = Module::with(['section.test', 'sections.test'])->findOrFail($id);
        $this->authorize('update', $module);

        $attachedTests = $this->testManagement->attachedTestsForModule($module);
        if ($this->testManagement->hasPublishedSnapshotTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($this->testManagement->hasArchivedTest($attachedTests)) {
            return response()->json(['status' => 'error', 'message' => 'Archived tests cannot be edited directly.'], 422);
        }

        $existingIds = DB::table('module_questions')
            ->where('module_id', $module->id)
            ->pluck('question_id')
            ->map(fn ($qid) => (int) $qid)
            ->all();

        foreach ($validated['question_ids'] as $qid) {
            if (! in_array((int) $qid, $existingIds, true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Question #{$qid} is not attached to module \"{$module->key}\".",
                ], 422);
            }
        }

        $this->testManagement->resequenceModuleQuestions($module->id, $validated['question_ids']);
        $this->testManagement->markModuleTestDirty($module);

        return response()->json([
            'status' => 'success',
            'message' => 'Module question order saved.',
        ]);
    }

    public function batchUpdate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module_ids' => ['required', 'array', 'min:1', 'max:200'],
            'module_ids.*' => ['required', 'integer', 'distinct', 'exists:modules,id'],
            'is_public' => ['required', 'boolean'],
        ]);

        $modules = Module::with(['section.test', 'sections.test'])
            ->whereIn('id', $validated['module_ids'])
            ->get();

        if ($modules->count() !== count($validated['module_ids'])) {
            abort(404);
        }

        foreach ($modules as $module) {
            $this->authorize('update', $module);
            $attachedTests = $this->testManagement->attachedTestsForModule($module);
            if ($this->testManagement->hasPublishedSnapshotTest($attachedTests)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Module \"{$module->key}\" belongs to an immutable published version.",
                ], 422);
            }
            if ($this->testManagement->hasArchivedTest($attachedTests)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Module \"{$module->key}\" belongs to an archived test and cannot be edited directly.",
                ], 422);
            }
        }

        $isPublic = (bool) $validated['is_public'];
        DB::transaction(function () use ($modules, $isPublic): void {
            foreach ($modules as $module) {
                $module->update(['is_public' => $isPublic]);
                $this->testManagement->markModuleTestDirty($module);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => $modules->count().' module(s) updated.',
            'updated_count' => $modules->count(),
        ]);
    }

    public function batchDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module_ids' => ['required', 'array', 'min:1', 'max:200'],
            'module_ids.*' => ['required', 'integer', 'distinct', 'exists:modules,id'],
            'delete_children' => ['nullable', 'boolean'],
        ]);

        $deleteChildren = $request->boolean('delete_children');
        $modules = Module::with(['section.test', 'sections.test'])
            ->whereIn('id', $validated['module_ids'])
            ->get();

        if ($modules->count() !== count($validated['module_ids'])) {
            abort(404);
        }

        if ($modules->count() !== count($validated['module_ids'])) {
            abort(404);
        }

        foreach ($modules as $module) {
            $this->authorize('delete', $module);
        }

        $deletedCount = 0;
        $blocked = [];

        foreach ($modules as $module) {
            $attachedTests = $this->testManagement->attachedTestsForModule($module);
            if ($this->testManagement->hasPublishedSnapshotTest($attachedTests)) {
                $blocked[] = ['id' => $module->id, 'message' => "Module \"{$module->key}\" belongs to an immutable published version."];
                continue;
            }

            try {
                $this->testManagement->deleteModule($module->id, $deleteChildren);
                foreach ($attachedTests as $attachedTest) {
                    $this->testManagement->markDraftDirty($attachedTest);
                }
                $deletedCount++;
            } catch (ValidationException $e) {
                $blocked[] = [
                    'id' => $module->id,
                    'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                ];
            }
        }

        if ($deletedCount === 0 && $blocked !== []) {
            return response()->json([
                'status' => 'error',
                'message' => $blocked[0]['message'] ?? 'Selected modules could not be deleted.',
                'blocked' => $blocked,
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$deletedCount} module(s) moved to Recycle Bin.".(count($blocked) > 0 ? ' '.count($blocked).' blocked.' : ''),
            'deleted_count' => $deletedCount,
            'blocked' => $blocked,
        ]);
    }

    public function export(Request $request, int|string $id, BulkQuestionImportService $bulkQuestionImport): Response
    {
        $validated = $request->validate([
            'format' => ['nullable', 'string', 'in:json,csv,zip'],
        ]);

        $module = Module::visibleTo($request->user())->findOrFail($id);
        $bundle = $bulkQuestionImport->exportModule($module, (string) ($validated['format'] ?? 'json'));

        return $bulkQuestionImport->toDownloadResponse($bundle);
    }
}

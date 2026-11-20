<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreTestRequest;
use App\Http\Requests\Admin\UpdateTestRequest;
use App\Models\Test;
use App\Services\DifficultyDistributionAdvisor;
use App\Services\TestManagementService;
use App\Services\TestStructureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TestController extends Controller
{
    protected TestManagementService $testManagement;

    public function __construct(TestManagementService $testManagement, private DifficultyDistributionAdvisor $difficultyAdvisor)
    {
        $this->testManagement = $testManagement;
    }

    public function store(StoreTestRequest $request): JsonResponse
    {
        $validated = $request->validated();
        if (($validated['status'] ?? 'draft') === 'active') {
            throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Create the test as a draft, add a valid structure, then activate it.']);
        }
        $validated['total_duration_minutes'] = 0;
        $validated['created_by'] = auth()->id();
        $validated['is_public'] = $request->boolean('is_public', false);
        $test = Test::create($validated);
        $family = \App\Models\TestFamily::create([
            'draft_test_id' => $test->id,
            'current_published_test_id' => null,
            'version_counter' => 0,
            'is_published' => false,
        ]);
        $test->update(['test_family_id' => $family->id]);

        return response()->json([
            'status' => 'success',
            'message' => 'Test created successfully',
            'data' => $test,
        ], 201);
    }

    public function update(UpdateTestRequest $request, int|string $id): JsonResponse
    {
        $test = Test::findOrFail($id);
        $this->authorize('update', $test);

        if ($test->version_number !== null) {
            abort(409, 'Published versions are immutable. Edit the family draft instead.');
        }

        $family = $this->testManagement->ensureFamilyForTest($test);

        $validated = $request->validated();
        if (isset($validated['test_type']) && $validated['test_type'] !== $test->test_type && $test->userTests()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['test_type' => 'Test type cannot change after student attempts exist. Clone the test into a new draft.']);
        }
        if (isset($validated['is_public'])) {
            $validated['is_public'] = filter_var($validated['is_public'], FILTER_VALIDATE_BOOLEAN);
        }

        $requestingPublish = isset($validated['status']) && $validated['status'] === 'active' && ! $family->is_published;
        $requestingUnpublish = isset($validated['status']) && $validated['status'] === 'draft' && $family->is_published;

        if ($family->is_published && ! $requestingUnpublish && ! $requestingPublish) {
            abort(409, 'Unpublish the test before editing its content.');
        }

        $publishedTest = null;
        $warnings = [];

        DB::transaction(function () use ($test, $validated, $requestingPublish, $requestingUnpublish, $request, &$publishedTest, &$warnings) {
            $test->update($validated);

            if ($requestingPublish) {
                $publishedTest = $this->testManagement->publishTest($test, $request->user());
                $warnings = $this->difficultyAdvisor->warnings($publishedTest);
            } elseif ($requestingUnpublish) {
                $this->testManagement->unpublishTest($test, $request->user());
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Test updated successfully',
            'data' => $publishedTest ?: $test->fresh(),
            'warnings' => $warnings,
        ]);
    }

    public function versions(Request $request, int|string $id): JsonResponse
    {
        $test = Test::findOrFail($id);
        $this->authorize('view', $test);

        $family = $this->testManagement->ensureFamilyForTest($test);
        $versions = Test::where('test_family_id', $family->id)
            ->whereNotNull('version_number')
            ->withCount('userTests')
            ->orderBy('version_number', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'family_id' => $family->id,
                'is_published' => (bool) $family->is_published,
                'version_counter' => $family->version_counter,
                'current_published_test_id' => $family->current_published_test_id,
                'draft_test_id' => $family->draft_test_id,
                'draft' => $family->draftTest ? [
                    'id' => $family->draftTest->id,
                    'title' => $family->draftTest->title,
                    'has_unpublished_changes' => (bool) $family->draftTest->has_unpublished_changes,
                ] : null,
                'versions' => $versions->map(fn (Test $v) => [
                    'id' => $v->id,
                    'version_number' => $v->version_number,
                    'published_at' => $v->published_at?->toIso8601String(),
                    'superseded_at' => $v->superseded_at?->toIso8601String(),
                    'attempts_count' => $v->user_tests_count,
                    'is_current' => $family->current_published_test_id === $v->id,
                ]),
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $perPage = min(50, max(5, (int) $request->input('limit', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = Test::visibleTo($request->user())
            ->where('title', '!=', 'Test Preview')
            ->whereNull('version_number')
            ->select(['id', 'title', 'test_type', 'status'])
            ->latest('id');

        if ($q !== '') {
            if (ctype_digit($q)) {
                $query->where('id', (int) $q);
            } else {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where('title', 'like', $like);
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

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $test = Test::findOrFail($id);
        $this->authorize('delete', $test);

        $force = $request->boolean('force_delete_attempts', false);
        if ($force) {
            $user = $request->user();
            if (!$user || $user->role !== 'admin') {
                abort(403, 'Only administrators can force-delete tests.');
            }
        }

        try {
            $this->testManagement->deleteTest((int) $id, $request->boolean('delete_children'), $force);

            return response()->json(['status' => 'success', 'message' => 'Test deleted.']);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Failed to delete test', ['exception' => $e]);

            return response()->json(['status' => 'error', 'message' => 'Failed to delete test. Please try again or contact support.'], 500);
        }
    }

    public function reorderLibrary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['sometimes', Rule::in(['library', 'featured'])],
            'test_ids' => ['required', 'array', 'min:1'],
            'test_ids.*' => ['required', 'integer', 'distinct', 'exists:tests,id'],
        ]);

        $this->testManagement->reorderLibrary($validated['test_ids'], (string) ($validated['scope'] ?? 'library'));

        return response()->json([
            'status' => 'success',
            'message' => 'Library display order updated.',
        ]);
    }

    public function bulkUpdateLibrary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['set_category', 'set_featured', 'set_public', 'rename_group', 'delete_group', 'reorder_groups'])],
            'test_ids' => ['required_if:action,set_category,set_featured,set_public', 'array', 'min:1'],
            'test_ids.*' => ['required', 'integer', 'distinct', 'exists:tests,id'],
            'ordered_test_ids' => ['sometimes', 'array'],
            'ordered_test_ids.*' => ['required', 'integer', 'distinct', 'exists:tests,id'],
            'library_category' => ['nullable', 'string', 'max:80'],
            'value' => ['required_if:action,set_featured,set_public', 'boolean'],
            'from_category' => ['required_if:action,rename_group,delete_group', 'string', 'max:80'],
            'to_category' => ['required_if:action,rename_group', 'string', 'max:80'],
            'ordered_categories' => ['required_if:action,reorder_groups', 'array', 'min:1'],
            'ordered_categories.*' => ['required', 'string', 'max:80'],
        ]);

        $this->testManagement->bulkUpdateLibrary($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Test library updated.',
        ]);
    }

    public function updateLibraryMetadata(Request $request, Test $test): JsonResponse
    {
        $this->authorize('update', $test);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'library_category' => ['nullable', 'string', 'max:80'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
            'test_type' => ['sometimes', 'required', Rule::in(array_keys(Test::libraryTypeOptions()))],
        ]);

        $updated = $this->testManagement->updateLibraryMetadata($test, $validated);
        $lockReason = $this->testManagement->libraryTypeLockReason($updated);

        return response()->json([
            'status' => 'success',
            'message' => 'Test library settings updated.',
            'data' => [
                'id' => $updated->id,
                'title' => $updated->title,
                'description' => $updated->description,
                'test_type' => $updated->test_type,
                'test_type_label' => Str::headline($updated->test_type),
                'is_public' => (bool) $updated->is_public,
                'is_featured' => $updated->isLibraryFeatured(),
                'library_category' => $updated->libraryCategory(),
                'library_order' => $updated->libraryOrder(),
                'can_edit_test_type' => $lockReason === null,
                'test_type_lock_reason' => $lockReason,
            ],
        ]);
    }
}

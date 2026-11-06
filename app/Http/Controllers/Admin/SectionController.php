<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Section;
use App\Models\Test;
use App\Services\TestManagementService;
use App\Http\Requests\Admin\StoreSectionRequest;
use App\Http\Requests\Admin\UpdateSectionRequest;
use App\Models\Module;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SectionController extends Controller
{
    protected TestManagementService $testManagement;

    public function __construct(TestManagementService $testManagement)
    {
        $this->testManagement = $testManagement;
    }

    public function store(StoreSectionRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $test = Test::findOrFail($validated['test_id']);
        $this->authorize('update', $test);

        if ($test->version_number !== null) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($test->family && $test->family->is_published) {
            return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
        }

        if (Section::where('test_id', $validated['test_id'])->where('type', $validated['type'])->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'This test already has a section for that type.',
            ], 422);
        }

        $validated['order'] = $validated['type'] === Section::TYPE_RW ? 1 : 2;
        if (empty($validated['name'])) {
            $validated['name'] = $validated['type'] === Section::TYPE_RW ? 'Reading and Writing' : 'Math';
        }
        $validated['created_by'] = auth()->id();
        $validated['is_public'] = $request->boolean('is_public', false);
        $section = Section::create($validated);

        $test->update(['has_unpublished_changes' => true]);

        return response()->json([
            'status' => 'success',
            'message' => 'Section created successfully',
            'data' => $section,
        ], 201);
    }

    public function update(UpdateSectionRequest $request, int|string $id): JsonResponse
    {
        $section = Section::with('test')->findOrFail($id);
        $this->authorize('update', $section);
        $test = $section->test;

        if ($test && $test->version_number !== null) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($test && $test->family && $test->family->is_published) {
            return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
        }

        $validated = $request->validated();
        if (isset($validated['is_public'])) {
            $validated['is_public'] = filter_var($validated['is_public'], FILTER_VALIDATE_BOOLEAN);
        }
        $section->update($validated);

        if ($test) {
            $test->update(['has_unpublished_changes' => true]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Section updated successfully',
            'data' => $section,
        ]);
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $section = Section::with('test')->findOrFail($id);
        $this->authorize('delete', $section);
        $test = $section->test;

        if ($test && $test->version_number !== null) {
            return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
        }
        if ($test && $test->family && $test->family->is_published) {
            return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
        }

        try {
            $this->testManagement->deleteSection((int) $id, $request->boolean('delete_children'));

            if ($test) {
                $test->update(['has_unpublished_changes' => true]);
            }

            return response()->json(['status' => 'success', 'message' => 'Section deleted.']);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Failed to delete section', ['exception' => $e]);
            return response()->json(['status' => 'error', 'message' => 'Failed to delete section. Please try again or contact support.'], 500);
        }
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $testId = $request->input('test_id');
        $perPage = min(50, max(5, (int) $request->input('limit', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = Section::visibleTo($request->user())
            ->whereHas('test', fn ($t) => $t->where('title', '!=', 'Test Preview')->whereNull('version_number'))
            ->with('test:id,title')
            ->latest('id');

        if ($testId && ctype_digit((string) $testId)) {
            $query->where('test_id', (int) $testId);
        }

        if ($q !== '') {
            if (ctype_digit($q)) {
                $query->where('id', (int) $q);
            } else {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where('name', 'like', $like);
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
}

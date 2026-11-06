<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreModuleRequest;
use App\Http\Requests\Admin\UpdateModuleRequest;
use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Services\TestManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
            if ($test->family && $test->family->is_published) {
                return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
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
            if ($test && $test->family && $test->family->is_published) {
                return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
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
                $module->section->test->update(['has_unpublished_changes' => true]);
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

        $attachedTests = $module->sections->map->test->filter()
            ->push($module->section?->test)
            ->filter()
            ->unique('id');

        foreach ($attachedTests as $attachedTest) {
            if ($attachedTest->version_number !== null) {
                return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
            }
            if ($attachedTest->family && $attachedTest->family->is_published) {
                return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
            }
        }

        $validated = $request->validated();
        if (isset($validated['is_public'])) {
            $validated['is_public'] = filter_var($validated['is_public'], FILTER_VALIDATE_BOOLEAN);
        }
        $module->update($validated);

        foreach ($attachedTests as $attachedTest) {
            $attachedTest->refreshTotalDuration();
            $attachedTest->update(['has_unpublished_changes' => true]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Module updated successfully',
            'data' => $module,
        ]);
    }

    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $module = Module::with(['section.test.family', 'sections.test.family'])->findOrFail($id);
        $this->authorize('delete', $module);

        $attachedTests = $module->sections->map->test->filter()
            ->push($module->section?->test)
            ->filter()
            ->unique('id');

        foreach ($attachedTests as $attachedTest) {
            if ($attachedTest->version_number !== null) {
                return response()->json(['status' => 'error', 'message' => 'Published versions are immutable.'], 422);
            }
            if ($attachedTest->family && $attachedTest->family->is_published) {
                return response()->json(['status' => 'error', 'message' => 'Unpublish the test before modifying its content.'], 422);
            }
        }

        try {
            $this->testManagement->deleteModule((int) $id, $request->boolean('delete_children'));

            foreach ($attachedTests as $attachedTest) {
                $attachedTest->update(['has_unpublished_changes' => true]);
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
}

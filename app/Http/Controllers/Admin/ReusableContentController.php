<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Section;
use App\Models\Test;
use App\Services\TestManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReusableContentController extends Controller
{
    public function __construct(
        private TestManagementService $testManagement,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $q = trim((string) $request->input('q', ''));
        $page = max(1, (int) $request->input('page', 1));
        $perPageInput = $request->input('per_page');

        $query = Test::visibleTo($request->user())
            ->where('title', '!=', 'Test Preview')
            ->whereNull('version_number')
            ->with(['sections.modules' => fn ($query) => $query->withCount('questions')])
            ->latest('id');

        if ($q !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $query->where('title', 'like', $like);
        }

        if ($perPageInput === 'all' || $request->boolean('all')) {
            $tests = $query->get();

            return response()->json([
                'tests' => $tests,
                'total' => $tests->count(),
                'current_page' => 1,
                'last_page' => 1,
            ]);
        }

        $perPage = min(200, max(10, (int) ($perPageInput ?: 100)));
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'tests' => $paginator->items(),
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function deriveSection(Request $request, Section $section): JsonResponse
    {
        $this->authorizeSourceSection($request, $section);
        $validated = $request->validate(['title' => 'required|string|max:255']);
        $test = $this->testManagement->deriveFromSection($section, $validated['title'], $request->user()->id);

        return response()->json($this->result($test), 201);
    }

    public function deriveModule(Request $request, Module $module): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'source_section_id' => 'required|integer|exists:sections,id',
        ]);
        $section = Section::findOrFail($validated['source_section_id']);
        abort_unless($section->modules()->whereKey($module->id)->exists(), 422, 'Module is not attached to the selected section.');
        $this->authorizeSourceSection($request, $section);
        $test = $this->testManagement->deriveFromModule($module, $section, $validated['title'], $request->user()->id);

        return response()->json($this->result($test), 201);
    }

    public function reuseSection(Request $request, Section $section): JsonResponse
    {
        $this->authorizeSourceSection($request, $section);
        $destination = $this->destination($request);
        $copy = $this->testManagement->copySection($section, $destination, $request->user()->id);
        $destination->update(['has_unpublished_changes' => true]);

        return response()->json($this->result($destination, $copy->id), 201);
    }

    public function reuseModule(Request $request, Module $module): JsonResponse
    {
        $validated = $request->validate([
            'destination_test_id' => 'required|integer|exists:tests,id',
            'source_section_id' => 'required|integer|exists:sections,id',
        ]);
        $sourceSection = Section::findOrFail($validated['source_section_id']);
        abort_unless($sourceSection->modules()->whereKey($module->id)->exists(), 422, 'Module is not attached to the selected section.');
        $this->authorizeSourceSection($request, $sourceSection);
        $destination = $this->destination($request);
        $targetSection = $destination->sections()->where('type', $sourceSection->type)->first();
        if (! $targetSection) {
            $targetSection = Section::create([
                'test_id' => $destination->id,
                'name' => $sourceSection->name,
                'type' => $sourceSection->type,
                'order' => $sourceSection->order,
                'created_by' => $request->user()->id,
                'is_public' => false,
            ]);
        }
        $copy = $this->testManagement->cloneModule($module, $targetSection, $request->user()->id);
        $destination->refreshTotalDuration();
        $destination->update(['has_unpublished_changes' => true]);

        return response()->json($this->result($destination, $copy->id), 201);
    }

    private function destination(Request $request): Test
    {
        $validated = $request->validate(['destination_test_id' => 'required|integer|exists:tests,id']);
        $test = Test::findOrFail($validated['destination_test_id']);
        $this->authorize('update', $test);
        abort_if($test->version_number !== null, 409, 'Published versions are immutable.');
        abort_if($test->status === 'archived', 409, 'Archived tests cannot be modified.');
        abort_unless(
            $test->status === 'draft' || ($test->family && $test->family->is_published && (int) $test->family->draft_test_id === (int) $test->id),
            409,
            'Destination test must be a draft.'
        );

        return $test;
    }

    private function authorizeSourceSection(Request $request, Section $section): void
    {
        $visible = Test::visibleTo($request->user())->whereKey($section->test_id)->exists();
        abort_unless($visible, 403, 'Source content is not available to you.');
    }

    /** @return array{status: string, data: Test|null, resource_id: int|null, builder_target: string} */
    private function result(Test $test, ?int $resourceId = null): array
    {
        return [
            'status' => 'success',
            'data' => $test->fresh('sections.modules'),
            'resource_id' => $resourceId,
            'builder_target' => route('home-dashboard.index'),
        ];
    }
}

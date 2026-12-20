<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Test;
use App\Models\UserTest;
use App\Services\AttemptEngine;
use App\Services\CommerceService;
use App\Services\TestManagementService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class PracticeController extends Controller
{
    public function __construct(private TestManagementService $testManagement) {}

    public function index(AttemptEngine $engine): View
    {
        $user = Auth::user();
        $isAdmin = $user->role === 'admin';

        $tests = Test::discoverableTo($user)
            ->leftJoin('test_families', 'test_families.id', '=', 'tests.test_family_id')
            ->select('tests.*')
            ->with([
                $isAdmin ? 'family.draftTest:id,created_at' : 'family',
                'sections.modules' => fn ($query) => $query->discoverableTo($user),
                'userTests' => fn ($query) => $query->visibleInGuestAnalytics($user)->where('user_id', $user->id)->with(['test.sections.modules', 'currentModule.section'])->orderBy('updated_at', 'desc'),
            ])
            ->where('tests.status', 'active')
            ->whereNull('tests.superseded_at')
            ->where(function ($q) {
                $q->whereNull('tests.test_family_id')
                    ->orWhere(function ($fq) {
                        $fq->whereNotNull('tests.version_number')
                            ->where('test_families.is_published', true)
                            ->whereColumn('test_families.current_published_test_id', 'tests.id');
                    });
            })
            ->where('tests.title', '!=', 'Test Preview')
            ->orderByRaw('CASE WHEN COALESCE(test_families.library_order, tests.library_order) IS NULL THEN 1 ELSE 0 END ASC')
            ->orderByRaw('COALESCE(test_families.library_order, tests.library_order) ASC')
            ->orderByDesc('tests.id')
            ->limit(100)
            ->get();

        $featuredTests = $tests
            ->filter(fn (Test $test) => $test->isLibraryFeatured())
            ->sortBy(fn (Test $test) => [
                $test->featuredOrder() === null ? 1 : 0,
                $test->featuredOrder() ?? PHP_INT_MAX,
                -$test->id,
            ])
            ->values();

        $groupedByCategory = $tests->groupBy(fn (Test $test) => trim((string) ($test->libraryCategory() ?? '')));
        $namedKeys = $groupedByCategory->keys()->filter(fn (string $key) => $key !== '')->values();
        $hasNamedGroups = $namedKeys->isNotEmpty();

        $orderedGroupKeys = $namedKeys->all();
        if ($groupedByCategory->has('')) {
            $orderedGroupKeys[] = '';
        }

        $libraryGroups = collect($orderedGroupKeys)->values()->map(function (string $rawCategory) use ($groupedByCategory, $hasNamedGroups, $featuredTests) {
            /** @var Collection<int, Test> $groupTests */
            $groupTests = $groupedByCategory->get($rawCategory, collect())->values();
            $isUngrouped = $rawCategory === '';

            return [
                'key' => $isUngrouped ? '__ungrouped__' : 'cat:'.$rawCategory,
                'raw_category' => $rawCategory,
                'is_ungrouped' => $isUngrouped,
                'name' => ! $isUngrouped
                    ? $rawCategory
                    : ($hasNamedGroups
                        ? 'Other practice tests'
                        : ($featuredTests->isNotEmpty() ? 'More practice tests' : 'Available tests')),
                'tests' => $groupTests,
            ];
        })->values();

        $inProgressAttempts = UserTest::query()
            ->where('user_id', $user->id)
            ->visibleInGuestAnalytics($user)
            ->where('status', 'in_progress')
            ->whereHas('test', fn ($q) => $q->where('title', '!=', 'Test Preview'))
            ->with(['test.sections.modules', 'currentModule.section'])
            ->orderByDesc('updated_at')
            ->get();

        $mergeStatesByTestId = $user->is_guest
            ? []
            : $engine->serializeMergeStatesForTests((int) $user->id, $tests);

        $typeLockReasons = $isAdmin ? $this->testManagement->libraryTypeLockReasons($tests) : [];
        $libraryTypeOptions = $isAdmin ? Test::libraryTypeOptions() : [];
        $commerceByTestId = $user->is_guest ? [] : app(CommerceService::class)->accessByTestId($user, $tests);
        $testCompositions = Test::compositionByTestIds($tests->pluck('id')->all());

        return view('student.practice.index', compact(
            'tests',
            'featuredTests',
            'libraryGroups',
            'hasNamedGroups',
            'user',
            'inProgressAttempts',
            'mergeStatesByTestId',
            'commerceByTestId',
            'testCompositions',
            'isAdmin',
            'typeLockReasons',
            'libraryTypeOptions',
        ));
    }

    public function show(UserTest $userTest): RedirectResponse
    {
        $this->authorize('view', $userTest);

        if ($userTest->status === 'in_progress') {
            // The engine only accepts the module the attempt currently holds
            // (AttemptEngine::assertIssued), so an attempt without
            // one cannot be resumed — send the student back to the library
            // instead of a half-empty score report.
            $moduleUlid = $userTest->currentModule?->ulid;

            return $moduleUlid
                ? redirect()->route('engine.session', ['ulid' => $moduleUlid, 'attempt' => $userTest->ulid])
                : redirect()->route('home.practice')->with('error', 'That practice attempt cannot be resumed.');
        }

        if ($userTest->status !== 'completed') {
            return redirect()->route('home.practice')->with('error', 'That practice attempt is no longer available.');
        }

        return redirect()->route('student.scores.show', $userTest);
    }

    public function resume(UserTest $userTest, AttemptEngine $engine): RedirectResponse
    {
        $this->authorize('view', $userTest);
        abort_unless($userTest->status === 'in_progress', 409, 'This attempt is no longer active.');

        // Idempotent: returns the module already issued, or issues the first one
        // for an attempt that never got past creation.
        $module = $engine->issueInitialModule($userTest, $userTest->test);

        return redirect()->route('engine.session', ['ulid' => $module->ulid, 'attempt' => $userTest->ulid]);
    }

    public function preview(): View
    {
        return view('student.practice.preview', [
            'user' => Auth::user(),
        ]);
    }

    public function destroy(UserTest $userTest): JsonResponse|RedirectResponse
    {
        $this->authorize('delete', $userTest);

        $userTest->delete();

        if (request()->wantsJson()) {
            return response()->json(['message' => 'Attempt deleted successfully.']);
        }

        return redirect()->route('home')->with('success', 'Practice attempt deleted.');
    }
}

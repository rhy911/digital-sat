<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Test;
use App\Models\UserTest;
use App\Services\AttemptEngine;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class PracticeController extends Controller
{
    public function index(): View
    {
        $user = Auth::user();
        $tests = Test::visibleTo($user)
            ->with([
                'sections.modules' => fn ($query) => $query->visibleTo($user),
                'userTests' => fn ($query) => $query->visibleInGuestAnalytics($user)->where('user_id', $user->id)->with(['test.sections.modules', 'currentModule.section'])->orderBy('updated_at', 'desc'),
            ])
            ->where('status', 'active')
            ->whereNull('superseded_at')
            ->where(function ($q) {
                $q->whereNull('test_family_id')
                    ->orWhere(function ($fq) {
                        $fq->whereNotNull('version_number')
                            ->whereHas('family', fn ($f) => $f->where('is_published', true)->whereColumn('current_published_test_id', 'tests.id'));
                    });
            })
            ->where('title', '!=', 'Test Preview')
            ->limit(100)
            ->get();

        return view('student.practice.index', compact('tests', 'user'));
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

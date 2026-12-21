<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Models\UserTest;
use App\Services\ExamSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait CompletesWebLogin
{
    protected function finalizeWebLoginSession(Request $request, User $user, ExamSessionService $examSessions): ?string
    {
        $request->session()->regenerate();

        if ($guestId = $request->session()->pull('link_guest_user_id')) {
            $examSessions->mergeGuestAccount((int) $guestId, $user);
        }

        $trialUlid = $request->session()->get('link_trial_attempt_ulid');
        if ($trialUlid && ! UserTest::ownedCompletedPublicTrial($user->id, $trialUlid)->exists()) {
            $request->session()->forget('link_trial_attempt_ulid');
            $trialUlid = null;
            $request->session()->put('link_trial_expired_notice', 'Your practice trial could not be saved. Your account is signed in, but this result is no longer available.');
        }

        $trialNotice = $request->session()->pull('link_trial_expired_notice');
        if ($trialUlid && $user->hasVerifiedEmail()) {
            if (($user->role !== 'teacher' || $user->isApprovedTeacher()) && ! $request->session()->has('url.intended')) {
                $request->session()->put('url.intended', route('student.scores.show', ['userTest' => $trialUlid]));
            }
            $request->session()->forget('link_trial_attempt_ulid');
        }

        return is_string($trialNotice) ? $trialNotice : null;
    }

    protected function webLoginRedirect(User $user, ?string $trialNotice = null): RedirectResponse
    {
        $response = $user->role === 'teacher' && ! $user->isApprovedTeacher()
            ? redirect()->route('dashboard')
            : redirect()->intended(route('dashboard'));

        return $trialNotice ? $response->with('warning', $trialNotice) : $response;
    }
}

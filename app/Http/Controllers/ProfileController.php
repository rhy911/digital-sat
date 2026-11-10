<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\ProfileService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    protected ProfileService $profileService;

    public function __construct(ProfileService $profileService)
    {
        $this->profileService = $profileService;
    }

    public function show(Request $request): View
    {
        return view('profile.show', [
            'user' => $request->user(),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $result = $this->profileService->updateProfile($user, $request->validated());

        if ($user->email_verified_at === null) {
            $mailSent = $result['mailSent'];
            $notice = $mailSent
                ? 'Profile updated. Please verify your new email.'
                : 'Profile updated, but we could not deliver your verification email. Please try resending it.';
            $flashType = $mailSent ? 'success' : 'warning';

            return redirect()->route('verify.email.notice')->with($flashType, $notice);
        }

        return redirect()->back()->with('success', 'Profile updated successfully.');
    }

    public function updateSharing(Request $request): RedirectResponse
    {
        $request->user()->update([
            'share_independent_practice' => $request->boolean('share_independent_practice'),
        ]);

        return redirect()->back()->with('success', 'Privacy preference saved.');
    }
}

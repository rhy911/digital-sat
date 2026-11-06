<?php

namespace App\Policies;

use App\Models\Test;
use App\Models\User;

class TestPolicy
{
    public function view(User $user, Test $test): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role === 'teacher') {
            if ($user->id === $test->created_by || $test->shares()->where('user_id', $user->id)->exists()) {
                return true;
            }

            if ($test->test_family_id && $test->family) {
                $draft = $test->family->draftTest;
                if ($draft && ($draft->created_by === $user->id || $draft->shares()->where('user_id', $user->id)->exists())) {
                    return true;
                }
            }
        }

        return false;
    }

    public function update(User $user, Test $test): bool
    {
        if ($user->role === 'admin') {
            return true;
        }
        
        if ($user->role === 'teacher') {
            return $user->id === $test->created_by;
        }

        return false;
    }

    public function delete(User $user, Test $test): bool
    {
        return $this->update($user, $test);
    }

    public function manageSharing(User $user, Test $test): bool
    {
        if ($user->role === 'admin') {
            return true;
        }

        return $user->role === 'teacher' && $user->id === $test->created_by;
    }

    public function clone(User $user, Test $test): bool
    {
        // For clone, maybe anyone can clone a visible test?
        // But the check in TestDashboardController was:
        // $originalTest = Test::visibleTo(auth()->user())->findOrFail($id);
        // It didn't have an explicit created_by check for cloning in the controller.
        // We'll leave clone as a controller check if it's just visibility, or return true here.
        return true;
    }
}

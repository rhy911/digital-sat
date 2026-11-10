<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class ProfileService
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{user: User, mailSent: bool}
     */
    public function updateProfile(User $user, array $data): array
    {
        $user->fill([
            'name' => $data['name'],
            'username' => $data['username'],
            'email' => $data['email'],
        ]);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        if (!empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        $mailSent = true;
        if ($user->email_verified_at === null) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $mailError) {
                $mailSent = false;
                \Illuminate\Support\Facades\Log::warning('Verification email delivery failed after profile update.', [
                    'user_id' => $user->id,
                    'error' => $mailError->getMessage(),
                ]);
            }
        }

        return ['user' => $user, 'mailSent' => $mailSent];
    }
}

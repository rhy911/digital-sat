<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ExamSessionService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class GoogleAuthController extends Controller
{
    use CompletesWebLogin;

    public function __construct(private ExamSessionService $examSessions) {}

    public static function isConfigured(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'));
    }

    public function redirect(Request $request): RedirectResponse
    {
        abort_unless(self::isConfigured(), 404);

        $state = Str::random(40);
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $request->session()->put([
            'google_oauth_state' => $state,
            'google_oauth_verifier' => $verifier,
        ]);

        $query = http_build_query([
            'client_id' => (string) config('services.google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$query);
    }

    public function callback(Request $request): RedirectResponse
    {
        $expectedState = $request->session()->pull('google_oauth_state');
        $verifier = $request->session()->pull('google_oauth_verifier');

        abort_unless(self::isConfigured(), 404);

        if ($request->filled('error')) {
            $message = $request->query('error') === 'access_denied'
                ? 'Google sign-in was cancelled. You can try again or sign in with email.'
                : 'Google sign-in could not be completed. Please try again.';

            return redirect()->route('signin')->with('error', $message);
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        if ($code === '' || ! is_string($expectedState) || $expectedState === '' || ! is_string($verifier) || $verifier === '' || ! hash_equals($expectedState, $state)) {
            return redirect()->route('signin')
                ->with('error', 'Your Google sign-in session expired. Please try again.');
        }

        try {
            $tokenResponse = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => (string) config('services.google.client_id'),
                'client_secret' => (string) config('services.google.client_secret'),
                'redirect_uri' => $this->redirectUri(),
                'grant_type' => 'authorization_code',
                'code_verifier' => $verifier,
            ]);

            $accessToken = (string) $tokenResponse->json('access_token', '');
            if (! $tokenResponse->successful() || $accessToken === '') {
                Log::warning('Google OAuth token exchange failed.', ['status' => $tokenResponse->status()]);

                return redirect()->route('signin')
                    ->with('error', 'We could not connect to Google. Please try again.');
            }

            $profileResponse = Http::withToken($accessToken)->timeout(10)
                ->get('https://openidconnect.googleapis.com/v1/userinfo');

            if (! $profileResponse->successful()) {
                Log::warning('Google OAuth userinfo fetch failed.', ['status' => $profileResponse->status()]);

                return redirect()->route('signin')
                    ->with('error', 'We could not connect to Google. Please try again.');
            }

            $sub = trim((string) $profileResponse->json('sub', ''));
            $email = strtolower(trim((string) $profileResponse->json('email', '')));
            $emailVerified = $profileResponse->json('email_verified') === true;

            if ($sub === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! $emailVerified) {
                return redirect()->route('signin')
                    ->with('error', 'Your Google account must have a verified email address to sign in.');
            }

            $googleName = trim((string) $profileResponse->json('name', ''));

            $result = null;
            for ($attempt = 1; ; $attempt++) {
                try {
                    $result = DB::transaction(function () use ($sub, $email, $googleName): User|string {
                        $user = User::withTrashed()
                            ->where('google_id', $sub)
                            ->where('is_guest', false)
                            ->lockForUpdate()
                            ->first();

                        if (! $user) {
                            $user = User::withTrashed()
                                ->where('email', $email)
                                ->where('is_guest', false)
                                ->lockForUpdate()
                                ->first();
                        }

                        if ($user) {
                            if ($user->trashed() || ! $user->is_active) {
                                return 'This account is not active. Please contact support for help.';
                            }

                            if ($user->google_id !== null && $user->google_id !== $sub) {
                                Log::warning('Google OAuth subject mismatch for existing email.', [
                                    'user_id' => $user->id,
                                    'email' => $email,
                                ]);

                                return 'This email is already linked to a different Google account. Please sign in with email or contact support.';
                            }

                            if ($user->google_id === null) {
                                if ($user->email_verified_at === null) {
                                    $user->password = Hash::make(Str::random(40));
                                    $user->setRememberToken(Str::random(60));
                                    $sessionTable = (string) config('session.table', 'sessions');
                                    if (Schema::hasTable($sessionTable) && Schema::hasColumn($sessionTable, 'user_id')) {
                                        DB::table($sessionTable)->where('user_id', $user->id)->delete();
                                    }
                                    $user->tokens()->delete();
                                    $user->email_verified_at = now();
                                }
                                $user->google_id = $sub;
                                $user->save();
                            }

                            return $user;
                        }

                        $base = Str::limit(Str::slug(Str::before($email, '@'), '_'), 30, '') ?: 'student';
                        $username = $base;
                        while (User::withTrashed()->where('username', $username)->exists()) {
                            $username = $base.'_'.Str::lower(Str::random(5));
                        }

                        $displayName = Str::limit($googleName !== '' ? $googleName : Str::before($email, '@'), 191, '');
                        $user = new User([
                            'name' => $displayName,
                            'username' => $username,
                            'email' => $email,
                            'password' => Hash::make(Str::random(40)),
                            'is_guest' => false,
                            'is_active' => true,
                        ]);
                        $user->role = 'student';
                        $user->google_id = $sub;
                        $user->email_verified_at = now();
                        $user->save();

                        return $user;
                    });
                    break;
                } catch (QueryException $e) {
                    if ($e->getCode() !== '23000' || $attempt >= 2) {
                        throw $e;
                    }
                }
            }

            if (is_string($result)) {
                return redirect()->route('signin')->with('error', $result);
            }

            Auth::login($result, true);

            $trialNotice = $this->finalizeWebLoginSession($request, $result, $this->examSessions);

            return $this->webLoginRedirect($result, $trialNotice);
        } catch (Throwable $e) {
            Log::error('Google OAuth callback error.', ['error' => $e->getMessage()]);

            return redirect()->route('signin')
                ->with('error', 'We could not sign you in with Google. Please try again.');
        }
    }

    private function redirectUri(): string
    {
        return (string) (config('services.google.redirect') ?: route('auth.google.callback'));
    }
}

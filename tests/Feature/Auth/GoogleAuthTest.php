<?php

namespace Tests\Feature\Auth;

use App\Models\Test as SatTest;
use App\Models\User;
use App\Models\UserTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private function configureGoogle(): void
    {
        config([
            'services.google.client_id' => 'test-google-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function fakeGoogleSuccess(array $profile): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fake-access-token',
                'token_type' => 'Bearer',
            ], 200),
            'https://openidconnect.googleapis.com/v1/userinfo' => Http::response($profile, 200),
        ]);
    }

    /**
     * @return array{guest: User, attempt: UserTest}
     */
    private function makeCompletedGuestTrial(): array
    {
        $test = SatTest::create([
            'title' => 'Google Trial Test',
            'test_type' => SatTest::TYPE_MODULE_ONLY,
            'break_duration_minutes' => 0,
            'status' => 'active',
            'is_public' => true,
        ]);
        $guest = User::factory()->create([
            'is_guest' => true,
            'role' => 'student',
            'email_verified_at' => now(),
        ]);
        $attempt = UserTest::create([
            'user_id' => $guest->id,
            'test_id' => $test->id,
            'status' => 'completed',
            'completed_at' => now(),
            'is_public_trial' => true,
        ]);

        return ['guest' => $guest, 'attempt' => $attempt];
    }

    public function test_google_buttons_hide_when_unconfigured_and_show_when_configured(): void
    {
        config(['services.google.client_id' => '', 'services.google.client_secret' => '']);
        ['guest' => $guest, 'attempt' => $attempt] = $this->makeCompletedGuestTrial();

        $this->get(route('signin'))->assertOk()->assertDontSee('Continue with Google');
        $this->get(route('signup'))->assertOk()->assertDontSee('Continue with Google');
        $this->get(route('auth.google'))->assertNotFound();

        $this->actingAs($guest)->get(route('public-trial.result', $attempt))
            ->assertOk()
            ->assertDontSee('Continue with Google');
        $this->actingAs($guest)->post(route('public-trial.account', [$attempt, 'google']))
            ->assertNotFound();

        $this->post(route('logout'));
        $this->configureGoogle();

        $this->get(route('signin'))->assertOk()->assertSee('Continue with Google');
        $this->get(route('signup'))->assertOk()
            ->assertSee('Continue with Google')
            ->assertSee('id="googleSignupBlock"', false);
        $teacherSignup = $this->get(route('signup', ['role' => 'teacher']))->assertOk();
        $this->assertMatchesRegularExpression('/id="googleSignupBlock"[^>]*\bhidden\b/', $teacherSignup->getContent());

        $this->actingAs($guest)->get(route('public-trial.result', $attempt))
            ->assertOk()
            ->assertSee('Continue with Google')
            ->assertSee(route('public-trial.account', [$attempt, 'google']), false);
    }

    public function test_redirect_includes_state_pkce_and_select_account_and_callback_guards_errors(): void
    {
        $this->configureGoogle();

        $redirect = $this->get(route('auth.google'));
        $target = (string) $redirect->headers->get('Location');
        parse_str((string) parse_url($target, PHP_URL_QUERY), $params);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $target);
        $this->assertSame('S256', $params['code_challenge_method'] ?? null);
        $this->assertSame('select_account', $params['prompt'] ?? null);
        $this->assertNotEmpty($params['code_challenge'] ?? null);
        $this->assertSame(session('google_oauth_state'), $params['state'] ?? null);

        $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', (string) session('google_oauth_verifier'), true)), '+/', '-_'), '=');
        $this->assertSame($expectedChallenge, $params['code_challenge']);

        // Cancelled by user
        $this->withSession(['google_oauth_state' => 'abc', 'google_oauth_verifier' => 'ver'])
            ->get(route('auth.google.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');

        // Mismatched state
        $this->withSession(['google_oauth_state' => 'expected', 'google_oauth_verifier' => 'ver'])
            ->get(route('auth.google.callback', ['code' => 'c1', 'state' => 'wrong']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');

        // Token exchange failure
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->withSession(['google_oauth_state' => 'st1', 'google_oauth_verifier' => 'ver1'])
            ->get(route('auth.google.callback', ['code' => 'bad', 'state' => 'st1']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');

        // Unverified email in Google profile
        $this->fakeGoogleSuccess([
            'sub' => 'sub-unverified',
            'email' => 'unverified@example.test',
            'email_verified' => false,
            'name' => 'No Verify',
        ]);
        $this->withSession(['google_oauth_state' => 'st2', 'google_oauth_verifier' => 'ver2'])
            ->get(route('auth.google.callback', ['code' => 'ok', 'state' => 'st2']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'unverified@example.test']);
    }

    public function test_new_google_user_creates_verified_student_with_unique_username_and_no_avatar(): void
    {
        $this->configureGoogle();
        $existing = User::factory()->create(['username' => 'alexkim']);
        $existing->delete(); // soft-deleted collision must still be avoided

        $this->fakeGoogleSuccess([
            'sub' => 'google-sub-123',
            'email' => 'Alex.Kim@Example.test',
            'email_verified' => true,
            'name' => 'Alex Kim',
            'picture' => 'https://lh3.googleusercontent.com/avatar.png',
        ]);

        $response = $this->withSession(['google_oauth_state' => 'okstate', 'google_oauth_verifier' => 'my-verifier'])
            ->get(route('auth.google.callback', ['code' => 'auth-code-1', 'state' => 'okstate']));

        $response->assertRedirect(route('dashboard'));

        Http::assertSent(fn (HttpClientRequest $req) => $req->url() === 'https://oauth2.googleapis.com/token'
            && ($req['code_verifier'] ?? null) === 'my-verifier');

        $user = User::where('email', 'alex.kim@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('student', $user->role);
        $this->assertSame('google-sub-123', $user->google_id);
        $this->assertSame('Alex Kim', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->avatar);
        $this->assertNotSame('alexkim', $user->username);
        $this->assertStringStartsWith('alexkim_', (string) $user->username);
        $this->assertNotEmpty($user->remember_token);
        $this->assertTrue(collect($response->headers->getCookies())->contains(fn ($c) => str_starts_with($c->getName(), 'remember_web_')));
    }

    public function test_existing_verified_user_links_google_id_and_preserves_role_and_password(): void
    {
        $this->configureGoogle();
        $teacher = User::factory()->teacher()->create([
            'email' => 'teacher.link@example.test',
            'password' => Hash::make('original-secret-pw'),
            'email_verified_at' => now(),
        ]);

        $this->fakeGoogleSuccess([
            'sub' => 'google-teacher-sub',
            'email' => 'teacher.link@example.test',
            'email_verified' => true,
            'name' => 'Different Google Name',
        ]);

        $this->withSession(['google_oauth_state' => 's1', 'google_oauth_verifier' => 'v1'])
            ->get(route('auth.google.callback', ['code' => 'c1', 'state' => 's1']))
            ->assertRedirect(route('dashboard'));

        $teacher->refresh();
        $this->assertAuthenticatedAs($teacher);
        $this->assertSame('teacher', $teacher->role);
        $this->assertSame('google-teacher-sub', $teacher->google_id);
        $this->assertTrue(Hash::check('original-secret-pw', $teacher->password));

        // Subsequent sign-in resolves directly by google_id
        $this->post(route('logout'));
        $this->withSession(['google_oauth_state' => 's2', 'google_oauth_verifier' => 'v2'])
            ->get(route('auth.google.callback', ['code' => 'c2', 'state' => 's2']))
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($teacher);
    }

    public function test_partial_google_credentials_hide_buttons_and_keep_guest_signed_in(): void
    {
        config([
            'services.google.client_id' => 'only-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => '',
        ]);
        ['guest' => $guest, 'attempt' => $attempt] = $this->makeCompletedGuestTrial();

        $this->get(route('signin'))->assertOk()->assertDontSee('Continue with Google');
        $this->get(route('signup'))->assertOk()->assertDontSee('Continue with Google');
        $this->get(route('auth.google'))->assertNotFound();

        $this->actingAs($guest)->get(route('public-trial.result', $attempt))
            ->assertOk()
            ->assertDontSee('Continue with Google');
        $this->actingAs($guest)->post(route('public-trial.account', [$attempt, 'google']))
            ->assertNotFound();
        $this->assertAuthenticatedAs($guest);
    }

    public function test_existing_unverified_user_rotates_password_and_purges_sessions_and_tokens_on_link(): void
    {
        $this->configureGoogle();
        $victim = User::factory()->student()->create([
            'email' => 'prehijack@example.test',
            'password' => Hash::make('attacker-chosen-pw'),
            'remember_token' => 'old-remember-token',
            'email_verified_at' => null,
        ]);
        DB::table('sessions')->insert([
            'id' => 'attacker-session-id',
            'user_id' => $victim->id,
            'payload' => base64_encode('attacker'),
            'last_activity' => time(),
        ]);
        $victim->createToken('attacker');

        $this->fakeGoogleSuccess([
            'sub' => 'google-real-owner',
            'email' => 'prehijack@example.test',
            'email_verified' => true,
            'name' => 'Real Owner',
        ]);

        $this->withSession(['google_oauth_state' => 's3', 'google_oauth_verifier' => 'v3'])
            ->get(route('auth.google.callback', ['code' => 'c3', 'state' => 's3']))
            ->assertRedirect(route('dashboard'));

        $victim->refresh();
        $this->assertAuthenticatedAs($victim);
        $this->assertSame('google-real-owner', $victim->google_id);
        $this->assertArrayNotHasKey('google_id', $victim->toArray());
        $this->assertNotNull($victim->email_verified_at);
        $this->assertFalse(Hash::check('attacker-chosen-pw', $victim->password));
        $this->assertNotSame('old-remember-token', $victim->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'attacker-session-id']);
        $this->assertSame(0, $victim->tokens()->count());
    }

    public function test_refuses_soft_deleted_inactive_or_conflicting_google_id_accounts(): void
    {
        $this->configureGoogle();

        $deleted = User::factory()->student()->create(['email' => 'deleted@example.test', 'email_verified_at' => now()]);
        $deleted->delete();
        $this->fakeGoogleSuccess(['sub' => 'sub-del', 'email' => 'deleted@example.test', 'email_verified' => true]);
        $this->withSession(['google_oauth_state' => 's1', 'google_oauth_verifier' => 'v1'])
            ->get(route('auth.google.callback', ['code' => 'c1', 'state' => 's1']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');
        $this->assertGuest();

        User::factory()->student()->create(['email' => 'banned@example.test', 'is_active' => false, 'email_verified_at' => now()]);
        $this->fakeGoogleSuccess(['sub' => 'sub-ban', 'email' => 'banned@example.test', 'email_verified' => true]);
        $this->withSession(['google_oauth_state' => 's2', 'google_oauth_verifier' => 'v2'])
            ->get(route('auth.google.callback', ['code' => 'c2', 'state' => 's2']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');
        $this->assertGuest();

        $linked = User::factory()->student()->create(['email' => 'conflict@example.test', 'email_verified_at' => now()]);
        $linked->google_id = 'original-sub';
        $linked->save();
        $this->fakeGoogleSuccess(['sub' => 'other-sub', 'email' => 'conflict@example.test', 'email_verified' => true]);
        $this->withSession(['google_oauth_state' => 's3', 'google_oauth_verifier' => 'v3'])
            ->get(route('auth.google.callback', ['code' => 'c3', 'state' => 's3']))
            ->assertRedirect(route('signin'))
            ->assertSessionHas('error');
        $this->assertGuest();
        $this->assertSame('original-sub', $linked->fresh()->google_id);
    }

    public function test_guest_trial_one_click_google_conversion_merges_attempt_and_redirects_to_score_report(): void
    {
        $this->configureGoogle();
        ['guest' => $guest, 'attempt' => $attempt] = $this->makeCompletedGuestTrial();

        $this->actingAs($guest)
            ->post(route('public-trial.account', [$attempt, 'google']))
            ->assertRedirect(route('auth.google'));
        $this->assertGuest();

        $this->get(route('auth.google'))->assertRedirect();
        $state = (string) session('google_oauth_state');

        $this->fakeGoogleSuccess([
            'sub' => 'google-trial-user',
            'email' => 'trial.google@example.test',
            'email_verified' => true,
            'name' => 'Trial Student',
        ]);

        $this->get(route('auth.google.callback', ['code' => 'trial-code', 'state' => $state]))
            ->assertRedirect(route('student.scores.show', ['userTest' => $attempt->ulid]));

        $student = User::where('email', 'trial.google@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($student);
        $this->assertSame($student->id, $attempt->fresh()->user_id);
    }

    public function test_google_login_preserves_checkout_intended_url_while_merging_guest_trial(): void
    {
        $this->configureGoogle();
        ['guest' => $guest, 'attempt' => $attempt] = $this->makeCompletedGuestTrial();
        $intended = route('commerce.checkout', ['kind' => 'lifetime']);

        $this->fakeGoogleSuccess([
            'sub' => 'google-checkout-user',
            'email' => 'buyer.google@example.test',
            'email_verified' => true,
            'name' => 'Buyer Student',
        ]);

        $this->withSession([
            'link_guest_user_id' => $guest->id,
            'link_trial_attempt_ulid' => $attempt->ulid,
            'url.intended' => $intended,
            'google_oauth_state' => 'ck-state',
            'google_oauth_verifier' => 'ck-ver',
        ])->get(route('auth.google.callback', ['code' => 'ck-code', 'state' => 'ck-state']))
            ->assertRedirect($intended);

        $buyer = User::where('email', 'buyer.google@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($buyer);
        $this->assertSame($buyer->id, $attempt->fresh()->user_id);
    }

    public function test_profile_shows_google_connected_note_only_for_google_linked_users(): void
    {
        $regular = User::factory()->student()->create(['email_verified_at' => now()]);
        $this->actingAs($regular)->get(route('profile'))
            ->assertOk()
            ->assertDontSee('Google sign-in is connected.');

        $googleUser = User::factory()->student()->create(['email_verified_at' => now()]);
        $googleUser->google_id = 'google-linked-profile';
        $googleUser->save();

        $this->actingAs($googleUser)->get(route('profile'))
            ->assertOk()
            ->assertSee('Google sign-in is connected.');
    }

    public function test_blank_google_name_falls_back_to_email_prefix(): void
    {
        $this->configureGoogle();
        $this->fakeGoogleSuccess([
            'sub' => 'google-no-name',
            'email' => 'maya.lin@example.test',
            'email_verified' => true,
            'name' => '',
        ]);

        $this->withSession(['google_oauth_state' => 'nm-state', 'google_oauth_verifier' => 'nm-ver'])
            ->get(route('auth.google.callback', ['code' => 'nm-code', 'state' => 'nm-state']))
            ->assertRedirect(route('dashboard'));

        $user = User::where('email', 'maya.lin@example.test')->firstOrFail();
        $this->assertSame('maya.lin', $user->name);
    }

    public function test_unapproved_teacher_linking_google_redirects_to_dashboard_over_trial_and_intended(): void
    {
        $this->configureGoogle();
        ['guest' => $guest, 'attempt' => $attempt] = $this->makeCompletedGuestTrial();
        $teacher = User::factory()->teacher()->create([
            'email' => 'pending.teacher@example.test',
            'teacher_approval_status' => 'pending',
            'email_verified_at' => now(),
        ]);

        $this->fakeGoogleSuccess([
            'sub' => 'google-pending-teacher',
            'email' => 'pending.teacher@example.test',
            'email_verified' => true,
            'name' => 'Pending Teacher',
        ]);

        $this->withSession([
            'link_guest_user_id' => $guest->id,
            'link_trial_attempt_ulid' => $attempt->ulid,
            'url.intended' => route('commerce.checkout', ['kind' => 'lifetime']),
            'google_oauth_state' => 'tp-state',
            'google_oauth_verifier' => 'tp-ver',
        ])->get(route('auth.google.callback', ['code' => 'tp-code', 'state' => 'tp-state']))
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($teacher);
    }

    public function test_expired_trial_warning_survives_dashboard_redirect_hop(): void
    {
        $this->configureGoogle();
        $this->fakeGoogleSuccess([
            'sub' => 'google-expired-trial',
            'email' => 'expired.trial@example.test',
            'email_verified' => true,
            'name' => 'Expired Trial',
        ]);

        $response = $this->withSession([
            'link_trial_attempt_ulid' => '01J00000000000000000000000',
            'google_oauth_state' => 'exp-state',
            'google_oauth_verifier' => 'exp-ver',
        ])->get(route('auth.google.callback', ['code' => 'exp-code', 'state' => 'exp-state']));

        $response->assertRedirect(route('dashboard'))
            ->assertSessionHas('warning', 'Your practice trial could not be saved. Your account is signed in, but this result is no longer available.');

        $this->get(route('dashboard'))
            ->assertRedirect(route('home'))
            ->assertSessionHas('warning', 'Your practice trial could not be saved. Your account is signed in, but this result is no longer available.');
    }

    public function test_google_redirect_middleware_handles_signed_in_student_and_guest(): void
    {
        $this->configureGoogle();
        $student = User::factory()->student()->create(['email_verified_at' => now()]);
        $guest = User::factory()->create(['is_guest' => true, 'role' => 'student', 'email_verified_at' => now()]);

        $this->actingAs($student)
            ->get(route('auth.google'))
            ->assertRedirect('/dashboard');

        $response = $this->actingAs($guest)
            ->get(route('auth.google'));
        $this->assertGuest();
        $this->assertStringStartsWith(
            'https://accounts.google.com/o/oauth2/v2/auth?',
            (string) $response->headers->get('Location')
        );
    }
}

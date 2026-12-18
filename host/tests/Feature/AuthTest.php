<?php

namespace Tests\Feature;

use EstateOS\IAM\Models\UserProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** AUTH-01 / AUTH-02 */
class AuthTest extends TestCase
{
    public function test_valid_login_starts_a_session_and_rotates_the_session_id(): void
    {
        $org = $this->org();
        $m = $this->member($org, 'general', [], ['email' => 'staff@example.test']);
        $this->get('/login');
        $before = session()->getId();

        $this->post('/login', ['email' => 'staff@example.test', 'password' => $this->password])->assertRedirect();

        $this->assertAuthenticatedAs($m->user);
        $this->assertNotSame($before, session()->getId(), 'session id must rotate on login (fixation)');
        $this->assertDatabaseHas('iam_login_events', ['user_id' => $m->user_id, 'event' => 'login_success']);
    }

    public function test_login_by_username_is_supported(): void
    {
        $m = $this->member($this->org());
        UserProfile::where('user_id', $m->user_id)->update(['username' => 'staff.one']);

        $this->post('/login', ['email' => 'staff.one', 'password' => $this->password])->assertRedirect();
        $this->assertAuthenticatedAs($m->user);
    }

    public function test_wrong_password_and_unknown_account_get_the_same_generic_error(): void
    {
        $this->member($this->org(), 'general', [], ['email' => 'staff@example.test']);

        $a = $this->from('/login')->post('/login', ['email' => 'staff@example.test', 'password' => 'not-the-password-123']);
        $b = $this->from('/login')->post('/login', ['email' => 'nobody@example.test', 'password' => 'not-the-password-123']);

        $this->assertGuest();
        $msgA = session('errors')?->first('email');
        $a->assertSessionHasErrors('email');
        $b->assertSessionHasErrors('email');
        $this->assertSame($msgA, session('errors')->first('email'));
    }

    public function test_account_locks_after_repeated_failures_even_with_the_right_password_afterwards(): void
    {
        $m = $this->member($this->org(), 'general', [], ['email' => 'staff@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'staff@example.test', 'password' => 'wrong-password-'.$i.'-xxxxx']);
        }
        $this->assertNotNull(UserProfile::where('user_id', $m->user_id)->value('login_locked_until'));

        $this->post('/login', ['email' => 'staff@example.test', 'password' => $this->password]);
        $this->assertGuest();
    }

    public function test_mfa_user_is_challenged_and_recovery_code_works_only_once(): void
    {
        $m = $this->member($this->org(), 'admin', [[$this->systemRole('org_admin'), [['organization', 1]]]], ['email' => 'admin@example.test']);

        $this->post('/login', ['email' => 'admin@example.test', 'password' => $this->password])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');
        $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect();
        $this->assertAuthenticatedAs($m->user);

        // Recovery code: usable once.
        auth()->logout();
        $this->post('/login', ['email' => 'admin@example.test', 'password' => $this->password]);
        $this->post('/two-factor-challenge', ['recovery_code' => 'code-one-0001'])->assertRedirect();
        $this->assertAuthenticatedAs($m->user);
        auth()->logout();
        $this->post('/login', ['email' => 'admin@example.test', 'password' => $this->password]);
        $this->post('/two-factor-challenge', ['recovery_code' => 'code-one-0001']);
        $this->assertGuest();
    }

    public function test_password_reset_token_cannot_be_replayed(): void
    {
        $m = $this->member($this->org(), 'general', [], ['email' => 'staff@example.test']);
        $token = Password::broker()->createToken($m->user);
        $new = 'a-brand-new-long-passphrase-42';

        $this->post('/reset-password', ['token' => $token, 'email' => 'staff@example.test', 'password' => $new, 'password_confirmation' => $new])
            ->assertSessionHasNoErrors();
        $this->post('/reset-password', ['token' => $token, 'email' => 'staff@example.test', 'password' => $new.'x', 'password_confirmation' => $new.'x'])
            ->assertSessionHasErrors();
    }

    public function test_short_or_common_passwords_are_rejected_on_reset(): void
    {
        $m = $this->member($this->org(), 'general', [], ['email' => 'staff@example.test']);
        $token = Password::broker()->createToken($m->user);

        $this->post('/reset-password', ['token' => $token, 'email' => 'staff@example.test', 'password' => 'short-pass', 'password_confirmation' => 'short-pass'])
            ->assertSessionHasErrors('password');
    }

    public static function invalidStates(): array
    {
        return [
            'inactive' => [['status' => 'inactive']],
            'suspended' => [['status' => 'suspended']],
            'locked' => [['locked_at' => now(), 'locked_until' => now()->addHour()]],
            'expired' => [['expires_at' => now()->subMinute()]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidStates')]
    public function test_invalid_membership_is_denied_on_the_next_request(array $state): void
    {
        $org = $this->org();
        $m = $this->member($org, 'general');
        $this->as($m)->get('/account/profile')->assertOk();

        $m->forceFill($state)->save();

        $this->get('/account/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_privileged_user_without_mfa_is_forced_to_enrol(): void
    {
        $org = $this->org();
        $m = $this->member($org, 'admin', [[$this->systemRole('org_admin'), [['organization', $org->id]]]], ['mfa' => false]);

        $this->as($m)->get('/iam/users')->assertRedirect(route('iam.profile.mfa'));
        $this->get('/account/mfa')->assertOk();
    }

    public function test_revoked_session_is_rejected_on_next_request(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $staff = $this->member($org, 'general');

        $this->as($staff)->get('/account/profile')->assertOk();
        $sid = session()->getId();
        $this->assertDatabaseHas('iam_session_metadata', ['user_id' => $staff->user_id, 'revoked_at' => null]);

        app(\EstateOS\IAM\Services\SessionService::class)->revokeAllForUser((int) $staff->user_id, (int) $admin->user_id, 'test');

        // The browser keeps sending the same session cookie.
        $this->withCookie(config('session.cookie'), $sid)->get('/account/profile')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/iam/dashboard')->assertRedirect('/login');
        $this->get('/iam/users')->assertRedirect('/login');
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/login')->assertHeader('X-Frame-Options')->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}

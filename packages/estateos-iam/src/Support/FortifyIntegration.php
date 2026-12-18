<?php

namespace EstateOS\IAM\Support;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\SecurityAlert;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\SecurityPolicyService;
use EstateOS\IAM\Services\SessionService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;

/**
 * Wires Fortify to IAM: generic login responses, account+IP throttling,
 * progressive lockout, membership validity at login, login events, authorized
 * landing page, Inertia auth screens.
 */
class FortifyIntegration
{
    public static function boot(): void
    {
        Fortify::loginView(fn (Request $r) => Inertia::render('Auth/Login', [
            'status' => session('status'),
            'canResetPassword' => true,
        ]));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('Auth/TwoFactorChallenge'));
        Fortify::requestPasswordResetLinkView(fn () => Inertia::render('Auth/ForgotPassword', ['status' => session('status')]));
        Fortify::resetPasswordView(fn (Request $r) => Inertia::render('Auth/ResetPassword', [
            'token' => $r->route('token'), 'email' => (string) $r->query('email'),
            'policy' => config('iam.policy_defaults.password'),
        ]));
        Fortify::confirmPasswordView(fn () => Inertia::render('Auth/ConfirmPassword'));

        Fortify::authenticateUsing([self::class, 'authenticate']);

        // Throttle by normalized account AND by IP (anti credential-stuffing; per-account limit is not a DoS lock).
        RateLimiter::for('login', function (Request $request) {
            $id = mb_strtolower(trim((string) $request->input(Fortify::username())));

            return [
                Limit::perMinute(5)->by('acct:'.hash('sha256', $id)),
                Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('two-factor', fn (Request $r) => Limit::perMinute(5)->by('2fa:'.$r->session()->get('login.id').'|'.$r->ip()));

        app()->singleton(LoginResponse::class, fn () => new class implements LoginResponse
        {
            public function toResponse($request)
            {
                return self::landing($request);
            }

            public static function landing($request)
            {
                $request->session()->put('iam.authenticated_at', time());
                $m = Membership::where('user_id', $request->user()->id)->validNow()->orderBy('id')->first();

                return $m ? redirect()->intended(route(Landing::routeFor($m))) : redirect()->route('iam.profile');
            }
        });
        app()->singleton(TwoFactorLoginResponse::class, fn () => new class implements TwoFactorLoginResponse
        {
            public function toResponse($request)
            {
                $request->session()->put('iam.authenticated_at', time());
                $m = Membership::where('user_id', $request->user()->id)->validNow()->orderBy('id')->first();

                return $m ? redirect()->intended(route(Landing::routeFor($m))) : redirect()->route('iam.profile');
            }
        });

        Event::listen(Login::class, function (Login $e) {
            $orgId = Membership::where('user_id', $e->user->id)->validNow()->orderBy('id')->value('organization_id');
            UserProfile::where('user_id', $e->user->id)->update([
                'last_login_at' => now(), 'last_login_ip' => request()->ip(), 'failed_login_count' => 0, 'login_locked_until' => null,
            ]);
            app(SessionService::class)->recordLoginEvent('login_success', $e->user->id, $orgId, $e->user->email, null);
            request()->session()->put('iam.authenticated_at', time());
            if ($orgId) {
                request()->session()->put('iam.organization_id', (int) $orgId);
            }
        });
        Event::listen(Logout::class, function (Logout $e) {
            if (! $e->user) {
                return;
            }
            $orgId = request()->session()->get('iam.organization_id');
            app(SessionService::class)->recordLoginEvent('logout', $e->user->id, $orgId, null, null);
            DB::table('iam_session_metadata')->where('session_hash', SessionService::hash(request()->session()->getId()))
                ->update(['revoked_at' => now(), 'revoke_reason' => 'logout']);
        });
        Event::listen(TwoFactorAuthenticationFailed::class, function ($e) {
            $orgId = Membership::where('user_id', $e->user->id)->orderBy('id')->value('organization_id');
            app(SessionService::class)->recordLoginEvent('mfa_failed', $e->user->id, $orgId, null, 'invalid_code');
        });
        Event::listen(PasswordReset::class, function (PasswordReset $e) {
            UserProfile::where('user_id', $e->user->id)->update(['password_changed_at' => now(), 'must_change_password' => false, 'failed_login_count' => 0, 'login_locked_until' => null]);
            app(SessionService::class)->revokeAllForUser((int) $e->user->id, (int) $e->user->id, 'password_reset');
            $orgId = Membership::where('user_id', $e->user->id)->orderBy('id')->value('organization_id');
            app(AuditLogger::class)->record([
                'organization_id' => $orgId, 'actor_id' => $e->user->id, 'module' => 'IAM', 'page' => 'Authentication',
                'action' => 'reset-password', 'event' => 'password.reset_completed', 'subject_type' => 'user', 'subject_id' => $e->user->id,
            ]);
        });
    }

    /**
     * Returns the user or null. All failures produce the same generic response
     * (Fortify's "These credentials do not match our records.").
     */
    public static function authenticate(Request $request)
    {
        $identifier = mb_strtolower(trim((string) $request->input(Fortify::username())));
        $password = (string) $request->input('password');
        $sessions = app(SessionService::class);
        $userModel = config('iam.user_model');

        $user = $userModel::where('email', $identifier)->first();
        if (! $user && config('iam.policy_defaults.auth.login_with_username', true) && preg_match('/^[a-z0-9._-]{3,64}$/', $identifier)) {
            $uid = UserProfile::where('username', $identifier)->value('user_id');
            $user = $uid ? $userModel::find($uid) : null;
        }
        if (! $user) {
            static $dummy = null;
            Hash::check($password, $dummy ??= Hash::make(Str::random(40))); // equalize timing
            $sessions->recordLoginEvent('login_failed', null, null, $identifier, 'unknown_identifier', $request);

            return null;
        }
        $profile = UserProfile::firstOrCreate(['user_id' => $user->id]);
        $orgId = Membership::where('user_id', $user->id)->orderBy('id')->value('organization_id');
        $lockout = app(SecurityPolicyService::class)->get((int) ($orgId ?? 0), 'lockout');

        if ($profile->login_locked_until && $profile->login_locked_until->isFuture()) {
            $sessions->recordLoginEvent('login_failed', $user->id, $orgId, $identifier, 'temporarily_locked', $request);

            return null;
        }
        if (! Hash::check($password, $user->password)) {
            $count = $profile->failed_login_count + 1;
            $update = ['failed_login_count' => $count];
            if ($count % $lockout['max_attempts'] === 0) {
                // Progressive: lock time doubles with each lockout window, capped at 24h.
                $factor = min(2 ** (intdiv($count, $lockout['max_attempts']) - 1), 96);
                $update['login_locked_until'] = now()->addMinutes(min($lockout['lock_minutes'] * $factor, 1440));
                $sessions->recordLoginEvent('lockout', $user->id, $orgId, $identifier, 'too_many_attempts', $request);
            }
            $profile->update($update);
            $sessions->recordLoginEvent('login_failed', $user->id, $orgId, $identifier, 'invalid_password', $request);
            if ($orgId && $count === (int) $lockout['alert_threshold']) {
                SecurityAlert::create([
                    'organization_id' => $orgId, 'severity' => 'high', 'type' => 'brute_force_suspected',
                    'title' => "Repeated failed sign-ins for {$user->name}", 'subject_user_id' => $user->id,
                    'details' => ['failed_attempts' => $count, 'last_ip' => $request->ip()],
                ]);
                app(\EstateOS\IAM\Services\Outbox::class)->push('SecurityAlertRaised', $orgId, ['type' => 'brute_force_suspected', 'user_id' => $user->id]);
            }

            return null;
        }
        if ($profile->is_service_account) {
            $sessions->recordLoginEvent('login_failed', $user->id, $orgId, $identifier, 'service_account', $request);

            return null;
        }
        $valid = Membership::where('user_id', $user->id)->validNow()->first();
        if (! $valid) {
            $sessions->recordLoginEvent('login_failed', $user->id, $orgId, $identifier, 'no_active_membership', $request);

            return null;
        }
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => Hash::make($password)])->save();
        }

        return $user;
    }
}

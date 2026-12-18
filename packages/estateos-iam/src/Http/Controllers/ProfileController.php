<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Rules\PasswordPolicy;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\NotificationService;
use EstateOS\IAM\Services\SessionService;
use EstateOS\IAM\Support\Manifest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/** Self service: own identity only — no route here accepts a target user id. */
class ProfileController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function profile()
    {
        $user = $this->ctx()->user();
        $profile = UserProfile::firstOrNew(['user_id' => $user->id]);

        return $this->page('profile', [
            'profile' => [
                'name' => $user->name, 'email' => $user->email, 'username' => $profile->username, 'phone' => $profile->phone,
                'designation' => $profile->designation, 'department' => $profile->department, 'employee_id' => $profile->employee_id,
                'last_login_at' => $profile->last_login_at?->toIso8601String(), 'password_changed_at' => $profile->password_changed_at?->toIso8601String(),
                'mfa' => $user->two_factor_confirmed_at !== null,
            ],
            'memberships' => Membership::where('user_id', $user->id)->with('organization')->get()->map(fn ($m) => [
                'organization' => $m->organization->name, 'user_type' => $m->user_type, 'status' => $m->displayStatus(),
                'expires_at' => $m->expires_at?->toIso8601String(), 'current' => (int) $m->id === (int) $this->me()->id,
            ]),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{6,32}$/'],
        ]);
        $user = $this->ctx()->user();
        DB::transaction(function () use ($user, $data) {
            $profile = UserProfile::firstOrCreate(['user_id' => $user->id]);
            $before = ['name' => $user->name, 'phone' => $profile->phone];
            $user->name = $data['name'];
            $user->save();
            $profile->update(['phone' => $data['phone'] ?? null, 'updated_by' => $user->id]);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'My Profile', 'action' => 'edit', 'event' => 'profile.updated',
                'subject_type' => 'membership', 'subject_id' => $this->me()->id, 'subject_label' => $user->name,
                'before' => $before, 'after' => ['name' => $data['name'], 'phone' => $data['phone'] ?? null],
            ]);
        });

        return $this->done('Profile updated.');
    }

    public function password()
    {
        return $this->page('profile.password', [
            'policy' => app(\EstateOS\IAM\Services\SecurityPolicyService::class)->get($this->org(), 'password'),
            'mustChange' => (bool) UserProfile::where('user_id', $this->ctx()->userId())->value('must_change_password'),
        ]);
    }

    public function changePassword(Request $request, SessionService $sessions, NotificationService $notify)
    {
        $user = $this->ctx()->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', new PasswordPolicy((int) $user->id, $user->email, $user->name)],
        ], ['current_password.current_password' => 'The current password is incorrect.']);
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Choose a password different from your current one.']);
        }
        DB::transaction(function () use ($user, $data, $sessions, $request) {
            $user->password = Hash::make($data['password']);
            $user->save();
            UserProfile::where('user_id', $user->id)->update(['password_changed_at' => now(), 'must_change_password' => false]);
            $sessions->revokeAllForUser((int) $user->id, (int) $user->id, 'password_changed', $request->session()->getId());
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Change Password', 'action' => 'change', 'event' => 'password.changed',
                'subject_type' => 'membership', 'subject_id' => $this->me()->id, 'subject_label' => $user->name,
            ]);
        });
        $request->session()->regenerate();
        $notify->notify((int) $user->id, $this->org(), 'security.password_changed', 'Your password was changed', 'If this was not you, contact your administrator immediately.', true);

        return $this->done('Password changed. Your other sessions were signed out.');
    }

    public function mfa(Request $request)
    {
        $user = $this->ctx()->user()->fresh();
        $pending = $user->two_factor_secret && ! $user->two_factor_confirmed_at;

        return $this->page('profile.mfa', [
            'mfa' => [
                'enabled' => $user->two_factor_confirmed_at !== null,
                'confirmed_at' => $user->two_factor_confirmed_at,
                'pending' => $pending,
                // QR and setup key are shown only during enrollment, never after confirmation.
                'qr_svg' => $pending ? $user->twoFactorQrCodeSvg() : null,
                'setup_key' => $pending ? decrypt($user->two_factor_secret) : null,
                'recovery_remaining' => $user->two_factor_recovery_codes ? count(json_decode(decrypt($user->two_factor_recovery_codes), true)) : 0,
                'required' => app(\EstateOS\IAM\Authorization\AuthorizationService::class)->mfaRequiredButMissing($this->me()) || $this->me()->isPrivileged(),
            ],
            'recoveryCodes' => session('recovery_codes'),
        ]);
    }

    public function enrollMfa(Request $request, EnableTwoFactorAuthentication $enable)
    {
        $user = $this->ctx()->user();
        if ($user->two_factor_confirmed_at) {
            return $this->done('MFA is already enabled.');
        }
        $enable($user, true);
        $this->audit->record(['module' => 'IAM', 'page' => 'My MFA', 'action' => 'enroll', 'event' => 'mfa.enrollment_started']);

        return $this->done('Scan the QR code with your authenticator app, then enter the 6-digit code.');
    }

    public function confirmMfa(Request $request, ConfirmTwoFactorAuthentication $confirm)
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $this->ctx()->user();
        $confirm($user, $data['code']); // throws ValidationException on a bad code
        $request->session()->regenerate(); // privilege change => rotate session id
        $this->audit->record(['module' => 'IAM', 'page' => 'My MFA', 'action' => 'enroll', 'event' => 'mfa.enabled']);
        app(NotificationService::class)->notify((int) $user->id, $this->org(), 'security.mfa_enabled', 'Multi-factor authentication enabled', null, true);
        $codes = json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true);

        return redirect()->route('iam.profile.mfa')->with('recovery_codes', $codes)->with('success', 'MFA enabled. Store your recovery codes safely — they are shown only once.');
    }

    public function recoverMfa(Request $request, GenerateNewRecoveryCodes $generate)
    {
        $user = $this->ctx()->user();
        abort_unless($user->two_factor_confirmed_at, 422, 'Enable MFA first.');
        $generate($user);
        $this->audit->record(['module' => 'IAM', 'page' => 'My MFA', 'action' => 'recover', 'event' => 'mfa.recovery_codes_regenerated']);
        $codes = json_decode(decrypt($user->fresh()->two_factor_recovery_codes), true);

        return redirect()->route('iam.profile.mfa')->with('recovery_codes', $codes)->with('success', 'New recovery codes generated. Previous codes no longer work.');
    }

    public function sessions(Request $request, SessionService $sessions)
    {
        $current = SessionService::hash($request->session()->getId());

        return $this->page('profile.sessions', [
            'sessions' => $sessions->liveQuery(null, $this->ctx()->userId())->orderByDesc('m.last_seen_at')
                ->get(['m.session_hash', 'm.ip_address', 'm.device', 'm.authenticated_at', 'm.last_seen_at'])
                ->map(fn ($s) => ['id' => $s->session_hash, 'ip' => $s->ip_address, 'device' => $s->device,
                    'authenticated_at' => $s->authenticated_at, 'last_seen_at' => $s->last_seen_at, 'current' => $s->session_hash === $current]),
        ]);
    }

    public function revokeSession(Request $request, SessionService $sessions)
    {
        $data = $request->validate(['id' => ['required', 'string']]);
        $userId = $this->ctx()->userId();
        DB::transaction(function () use ($data, $sessions, $userId, $request) {
            if ($data['id'] === 'others') {
                $n = $sessions->revokeAllForUser($userId, $userId, 'self_revoke_others', $request->session()->getId());
            } else {
                // Own identity only: the hash must belong to the current user.
                $owned = DB::table('iam_session_metadata')->where('session_hash', $data['id'])->where('user_id', $userId)->exists();
                abort_unless($owned && preg_match('/^[a-f0-9]{64}$/', $data['id']), 404);
                $n = $sessions->revokeByHash($data['id'], $userId, 'self_revoke');
            }
            $this->audit->record(['module' => 'IAM', 'page' => 'My Sessions', 'action' => 'revoke', 'event' => 'session.self_revoked', 'after' => ['count' => $n]]);
        });

        return $this->done('Session(s) signed out.');
    }

    public function preferences()
    {
        $prefs = DB::table('iam_user_preferences')->where('user_id', $this->ctx()->userId())->first();
        $landing = collect(app(Manifest::class)->pages())->filter(fn ($p, $id) => ($p['navigation'] ?? false) && ! str_contains($p['path'], '{') && $this->authz()->can($p['permission']))
            ->map(fn ($p) => ['value' => $p['route_name'], 'label' => $p['group'].' › '.$p['label']])->values();

        return $this->page('profile.preferences', [
            'preferences' => [
                'locale' => $prefs->locale ?? 'en', 'timezone' => $prefs->timezone ?? 'Asia/Dhaka', 'date_format' => $prefs->date_format ?? 'd M Y',
                'theme' => $prefs->theme ?? 'light', 'landing_page' => $prefs->landing_page,
                'notification_channels' => $prefs?->notification_channels ? json_decode($prefs->notification_channels, true) : ['in_app', 'email'],
            ],
            'options' => [
                'landing' => $landing,
                'timezones' => ['Asia/Dhaka', 'UTC', 'Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'America/New_York'],
                'date_formats' => ['d M Y', 'Y-m-d', 'd/m/Y', 'm/d/Y'],
            ],
        ]);
    }

    public function updatePreferences(Request $request)
    {
        $data = $request->validate([
            'locale' => ['required', 'in:en,bn'], 'timezone' => ['required', 'timezone:all'],
            'date_format' => ['required', 'in:d M Y,Y-m-d,d/m/Y,m/d/Y'], 'theme' => ['required', 'in:light,dark,system'],
            'landing_page' => ['nullable', 'string', 'max:80'],
            'notification_channels' => ['present', 'array'], 'notification_channels.*' => ['in:in_app,email'],
        ]);
        if ($data['landing_page'] && ! collect(app(Manifest::class)->pages())->contains(fn ($p) => $p['route_name'] === $data['landing_page'] && $this->authz()->can($p['permission']))) {
            throw ValidationException::withMessages(['landing_page' => 'Choose a page you have access to.']);
        }
        DB::table('iam_user_preferences')->updateOrInsert(['user_id' => $this->ctx()->userId()], [
            'locale' => $data['locale'], 'timezone' => $data['timezone'], 'date_format' => $data['date_format'], 'theme' => $data['theme'],
            'landing_page' => $data['landing_page'], 'notification_channels' => json_encode(array_values($data['notification_channels'])), 'updated_at' => now(),
        ]);
        $this->audit->record(['module' => 'IAM', 'page' => 'Preferences', 'action' => 'edit', 'event' => 'preferences.updated', 'after' => $data]);

        return $this->done('Preferences saved. Mandatory security notifications are always delivered.');
    }

    public function readNotifications()
    {
        DB::table('iam_notifications')->where('user_id', $this->ctx()->userId())->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    /** Switch organization context: authenticated POST, membership validated, session rotated. */
    public function switchContext(Request $request)
    {
        $data = $request->validate(['organization_id' => ['required', 'integer']]);
        $m = Membership::where('user_id', $this->ctx()->userId())->where('organization_id', $data['organization_id'])->validNow()->first();
        if (! $m) {
            abort(404);
        }
        $request->session()->regenerate();
        $request->session()->put('iam.organization_id', (int) $m->organization_id);
        $this->audit->record(['organization_id' => $m->organization_id, 'module' => 'IAM', 'page' => 'Context', 'action' => 'switch', 'event' => 'context.switched']);

        return redirect()->route(\EstateOS\IAM\Support\Landing::routeFor($m))->with('success', 'Switched to '.$m->organization->name.'.');
    }
}

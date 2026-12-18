<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Exceptions\StaleVersionException;
use EstateOS\IAM\Models\Invitation;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * User lifecycle (spec section 4). Every command: validates invariants, locks the
 * membership row, checks the optimistic version, writes status history, audit and
 * outbox in ONE transaction, and revokes sessions when access is reduced.
 */
class UserLifecycleService
{
    /** Allowed status transitions (lock/unlock are separate security metadata). */
    public const TRANSITIONS = [
        'activate' => ['from' => ['pending', 'inactive', 'suspended', 'expired'], 'to' => 'active'],
        'deactivate' => ['from' => ['active', 'pending'], 'to' => 'inactive'],
        'suspend' => ['from' => ['active'], 'to' => 'suspended'],
        'archive' => ['from' => ['pending', 'inactive', 'suspended', 'expired'], 'to' => 'archived'],
        'expire' => ['from' => ['active'], 'to' => 'expired'],
    ];

    public function __construct(
        private readonly IamContext $context,
        private readonly AuthorizationService $auth,
        private readonly FieldPolicy $fields,
        private readonly RoleService $roles,
        private readonly SessionService $sessions,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Create user identity (or attach existing identity) + membership + role assignments.
     * Returns [membership, inviteUrl|null].
     */
    public function create(array $data): array
    {
        $actor = $this->context->membership();
        $org = (int) $actor->organization_id;
        $email = self::normalizeEmail($data['email']);
        $this->assertTypeAssignable($data['user_type']);

        return DB::transaction(function () use ($data, $actor, $org, $email) {
            $userModel = config('iam.user_model');
            $user = $userModel::where('email', $email)->lockForUpdate()->first();
            if ($user) {
                if (Membership::where('organization_id', $org)->where('user_id', $user->id)->exists()) {
                    throw new DomainRuleException('A user with this email already exists in this organization.', 'email');
                }
                // Global identity exists: attach a new membership, never touch credentials.
            } else {
                $user = new $userModel;
                $user->name = trim($data['name']);
                $user->email = $email;
                $user->password = Hash::make(Str::random(64)); // unusable until invitation accepted
                $user->save();
            }
            if (! empty($data['username']) && UserProfile::where('username', $data['username'])->where('user_id', '!=', $user->id)->exists()) {
                throw new DomainRuleException('This username is already taken.', 'username');
            }

            UserProfile::updateOrCreate(['user_id' => $user->id], array_filter([
                'username' => $data['username'] ?? null,
                'employee_id' => $data['employee_id'] ?? null,
                'phone' => $data['phone'] ?? null,
                'designation' => $data['designation'] ?? null,
                'department' => $data['department'] ?? null,
                'manager_user_id' => $data['manager_user_id'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'created_by' => $this->context->userId(),
                'updated_by' => $this->context->userId(),
            ], fn ($v) => $v !== null));

            DB::table('iam_user_preferences')->insertOrIgnore([
                'user_id' => $user->id, 'locale' => $data['locale'] ?? 'en', 'timezone' => $data['timezone'] ?? 'Asia/Dhaka',
                'date_format' => 'd M Y', 'theme' => 'light', 'notification_channels' => json_encode(['in_app', 'email']),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $membership = Membership::create([
                'organization_id' => $org,
                'user_id' => $user->id,
                'user_type' => $data['user_type'],
                'status' => 'pending',
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'expires_at' => ! empty($data['expires_at']) ? Carbon::parse($data['expires_at'])->utc() : null,
                'created_by' => $this->context->userId(),
                'updated_by' => $this->context->userId(),
            ]);
            $this->history($membership, null, 'pending', 'created');

            foreach ($data['roles'] as $assignment) {
                $this->roles->assign($membership, (int) $assignment['role_id'], $assignment['scope'], $assignment['starts_at'] ?? $data['starts_at'], $assignment['expires_at'] ?? $data['expires_at'] ?? null, 'Initial assignment', false);
            }
            $this->roles->assignSelfService($membership);

            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'create', 'event' => 'user.created',
                'subject_type' => 'membership', 'subject_id' => $membership->id, 'subject_label' => $user->name,
                'after' => ['email' => $email, 'user_type' => $membership->user_type, 'starts_at' => (string) $membership->starts_at,
                    'expires_at' => (string) $membership->expires_at, 'roles' => array_column($data['roles'], 'role_id')],
            ]);

            $url = ($data['send_invite'] ?? true) ? $this->issueInvitation($membership) : null;

            return [$membership, $url];
        });
    }

    public function update(Membership $m, array $data, int $expectedVersion): Membership
    {
        $actor = $this->context->membership();
        if ($m->id === $actor->id && isset($data['user_type']) && $data['user_type'] !== $m->user_type) {
            throw new DomainRuleException('You cannot change your own user type.', 'user_type');
        }
        if (isset($data['user_type']) && $data['user_type'] !== $m->user_type) {
            $this->assertTypeAssignable($data['user_type']);
            $this->assertTypeAssignable($m->user_type);
        }

        return DB::transaction(function () use ($m, $data, $expectedVersion) {
            $m = Membership::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($m->version !== $expectedVersion) {
                throw new StaleVersionException;
            }
            $profile = UserProfile::firstOrCreate(['user_id' => $m->user_id]);
            $user = $m->user;

            $profileFields = ['employee_id' => 'iam.user.employee_id', 'phone' => 'iam.user.phone', 'remarks' => 'iam.user.remarks', 'manager_user_id' => 'iam.user.manager'];
            $changedProtected = [];
            foreach ($profileFields as $attr => $fieldKey) {
                if (array_key_exists($attr, $data) && (string) $data[$attr] !== (string) $profile->$attr) {
                    $changedProtected[$fieldKey] = $attr;
                }
            }
            $this->fields->assertWritable($this->context->membership(), $changedProtected);

            if (! empty($data['username']) && UserProfile::where('username', $data['username'])->where('user_id', '!=', $m->user_id)->exists()) {
                throw new DomainRuleException('This username is already taken.', 'username');
            }
            if (! empty($data['manager_user_id']) && (int) $data['manager_user_id'] === (int) $m->user_id) {
                throw new DomainRuleException('A user cannot be their own manager.', 'manager_user_id');
            }

            $before = $this->snapshot($m, $profile, $user);
            $user->name = trim($data['name'] ?? $user->name);
            $user->save();
            foreach (['username', 'designation', 'department', 'employee_id', 'phone', 'remarks', 'manager_user_id'] as $attr) {
                if (array_key_exists($attr, $data)) {
                    $profile->$attr = $data[$attr] === '' ? null : $data[$attr];
                }
            }
            $profile->updated_by = $this->context->userId();
            $profile->save();

            foreach (['user_type', 'starts_at', 'expires_at'] as $attr) {
                if (array_key_exists($attr, $data)) {
                    $m->$attr = in_array($attr, ['starts_at', 'expires_at'], true) && $data[$attr] ? Carbon::parse($data[$attr])->utc() : ($data[$attr] ?: null);
                }
            }
            if ($m->expires_at && $m->starts_at && $m->expires_at->lte($m->starts_at)) {
                throw new DomainRuleException('Expiry date must be after the effective date.', 'expires_at');
            }
            if ($m->isDirty('user_type') && $m->getOriginal('user_type') === 'super_admin') {
                $this->assertNotLastSuperAdmin($m);
            }
            $m->version++;
            $m->updated_by = $this->context->userId();
            $m->save();

            $after = $this->snapshot($m, $profile, $user);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'edit', 'event' => 'user.updated',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $user->name,
                'before' => array_diff_assoc($before, $after), 'after' => array_diff_assoc($after, $before),
                'reason' => $data['reason'] ?? null,
            ]);

            return $m;
        });
    }

    /** activate | deactivate | suspend | archive | expire */
    public function transition(Membership $m, string $action, ?string $reason, ?int $expectedVersion = null): Membership
    {
        $rule = self::TRANSITIONS[$action] ?? throw new DomainRuleException('Unknown status action.');
        $this->assertNotSelf($m, $action);

        return DB::transaction(function () use ($m, $action, $rule, $reason, $expectedVersion) {
            $m = Membership::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && $m->version !== $expectedVersion) {
                throw new StaleVersionException;
            }
            if (! in_array($m->status, $rule['from'], true)) {
                throw new DomainRuleException("Cannot $action a user whose status is {$m->status}.", 'status');
            }
            if ($rule['to'] !== 'active' && $m->user_type === 'super_admin') {
                $this->assertNotLastSuperAdmin($m);
            }
            if ($action === 'activate') {
                $this->assertActivatable($m);
            }
            $from = $m->status;
            $m->status = $rule['to'];
            $m->version++;
            $m->updated_by = $this->context->has() ? $this->context->userId() : null;
            $m->save();
            $this->history($m, $from, $m->status, $reason);

            if ($m->status !== 'active') {
                $this->offboardAccess($m, "status_$m->status");
            }
            $this->audit->record([
                'organization_id' => $m->organization_id,
                'module' => 'IAM', 'page' => 'User Management', 'action' => $action, 'event' => "user.$action",
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                'before' => ['status' => $from], 'after' => ['status' => $m->status], 'reason' => $reason,
            ]);
            $this->outbox->push('MembershipStatusChanged', (int) $m->organization_id, ['membership_id' => $m->id, 'from' => $from, 'to' => $m->status]);
            $this->notifications->notify((int) $m->user_id, (int) $m->organization_id, 'account.status',
                'Your account status changed to '.ucfirst($m->status), $reason, true);

            return $m;
        });
    }

    public function lock(Membership $m, string $reason, ?string $until): Membership
    {
        $this->assertNotSelf($m, 'lock');

        return DB::transaction(function () use ($m, $reason, $until) {
            $m = Membership::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($m->isLocked()) {
                throw new DomainRuleException('This account is already locked.', 'status');
            }
            if ($m->user_type === 'super_admin') {
                $this->assertNotLastSuperAdmin($m);
            }
            $m->forceFill([
                'locked_at' => now(), 'locked_until' => $until ? Carbon::parse($until)->utc() : null,
                'lock_reason' => $reason, 'locked_by' => $this->context->userId(), 'version' => $m->version + 1,
            ])->save();
            $this->offboardAccess($m, 'locked', false);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'lock', 'event' => 'user.locked',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                'after' => ['locked_until' => (string) $m->locked_until], 'reason' => $reason,
            ]);

            return $m;
        });
    }

    public function unlock(Membership $m, string $reason): Membership
    {
        $this->assertNotSelf($m, 'unlock');

        return DB::transaction(function () use ($m, $reason) {
            $m = Membership::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($m->locked_at === null) {
                throw new DomainRuleException('This account is not locked.', 'status');
            }
            $m->forceFill(['locked_at' => null, 'locked_until' => null, 'lock_reason' => null, 'locked_by' => null, 'version' => $m->version + 1])->save();
            UserProfile::where('user_id', $m->user_id)->update(['failed_login_count' => 0, 'login_locked_until' => null]);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'unlock', 'event' => 'user.unlocked',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name, 'reason' => $reason,
            ]);

            return $m;
        });
    }

    /** Issue a fresh single-use invitation (previous ones revoked). Returns the URL (also emailed). */
    public function issueInvitation(Membership $m): string
    {
        if (in_array($m->status, ['archived'], true)) {
            throw new DomainRuleException('Archived users cannot be invited.', 'status');
        }
        $token = Str::random(64);
        Invitation::where('membership_id', $m->id)->whereNull('consumed_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Invitation::create([
            'organization_id' => $m->organization_id, 'membership_id' => $m->id, 'user_id' => $m->user_id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours((int) config('iam.invitation_ttl_hours', 72)),
            'created_by' => $this->context->has() ? $this->context->userId() : null,
        ]);
        $url = URL::route('invite.accept', ['token' => $token]);
        $this->notifications->notify((int) $m->user_id, (int) $m->organization_id, 'account.invitation',
            'You have been invited to EstateOS', "Set your password using this single-use link (valid ".config('iam.invitation_ttl_hours')." hours): $url", true);
        $this->audit->record([
            'organization_id' => $m->organization_id,
            'module' => 'IAM', 'page' => 'User Management', 'action' => 'invite', 'event' => 'user.invited',
            'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
        ]);
        $this->outbox->push('UserInvited', (int) $m->organization_id, ['membership_id' => $m->id]);

        return $url;
    }

    /** Accept invitation: single use, unexpired, hashed lookup. Sets password and activates if effective. */
    public function acceptInvitation(string $token, string $password): Membership
    {
        return DB::transaction(function () use ($token, $password) {
            $inv = Invitation::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $inv || $inv->consumed_at || $inv->revoked_at || $inv->expires_at->isPast()) {
                throw new DomainRuleException('This invitation link is invalid or has expired.', 'token');
            }
            $m = Membership::whereKey($inv->membership_id)->lockForUpdate()->firstOrFail();
            $user = $m->user;
            $user->password = Hash::make($password);
            $user->email_verified_at ??= now(); // possession of the emailed link verifies the address
            $user->save();
            UserProfile::where('user_id', $user->id)->update(['password_changed_at' => now(), 'must_change_password' => false]);
            $inv->consumed_at = now();
            $inv->save();
            if ($m->status === 'pending' && $m->starts_at->lte(now())) {
                $m->status = 'active';
                $m->version++;
                $m->save();
                $this->history($m, 'pending', 'active', 'invitation accepted', (int) $user->id);
            }
            $this->audit->record([
                'organization_id' => $m->organization_id, 'actor_id' => $user->id,
                'module' => 'IAM', 'page' => 'Invitation', 'action' => 'accept', 'event' => 'user.invitation_accepted',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $user->name,
            ]);

            return $m;
        });
    }

    /** Admin reset: revoke sessions and send a secure single-use reset link (never a password). */
    public function adminResetPassword(Membership $m): void
    {
        $this->assertNotSelf($m, 'reset the password of');
        DB::transaction(function () use ($m) {
            $user = $m->user;
            $this->sessions->revokeAllForUser((int) $user->id, $this->context->userId(), 'admin_password_reset');
            UserProfile::where('user_id', $user->id)->update(['must_change_password' => true]);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'reset-password', 'event' => 'user.password_reset_requested',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $user->name,
            ]);
        });
        Password::broker(config('fortify.passwords', 'users'))->sendResetLink(['email' => $m->user->email]);
    }

    public function revokeSessions(Membership $m, string $reason): int
    {
        return DB::transaction(function () use ($m, $reason) {
            $count = $this->sessions->revokeAllForUser((int) $m->user_id, $this->context->userId(), 'admin_revoke');
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Management', 'action' => 'revoke-sessions', 'event' => 'user.sessions_revoked',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                'after' => ['revoked' => $count], 'reason' => $reason,
            ]);
            $this->outbox->push('SessionRevoked', (int) $m->organization_id, ['user_id' => $m->user_id, 'count' => $count]);

            return $count;
        });
    }

    /** Clone: copies ONLY permitted role assignments + scopes. Never credentials, MFA, sessions. */
    public function cloneFrom(Membership $source, array $data): array
    {
        $roles = [];
        foreach ($source->roleAssignments()->activeNow()->with('role')->get() as $a) {
            if ($a->role?->code === RoleService::SELF_SERVICE) {
                continue;
            }
            $roles[] = [
                'role_id' => $a->role_id,
                'scope' => DB::table('iam_scope_entries')->where('scope_set_id', $a->scope_set_id)->get()
                    ->map(fn ($e) => ['type' => $e->resource_type, 'id' => (int) $e->resource_id, 'include_descendants' => (bool) $e->include_descendants, 'ownership_mode' => $e->ownership_mode])->all(),
            ];
        }
        $profile = UserProfile::where('user_id', $source->user_id)->first();

        return $this->create(array_merge([
            'user_type' => $source->user_type,
            'designation' => $profile?->designation,
            'department' => $profile?->department,
            'starts_at' => now()->toIso8601String(),
            'roles' => $roles,
        ], $data));
    }

    /** Expire memberships past their expiry date (scheduled job + synchronous guard). */
    public function expireDue(): int
    {
        $count = 0;
        Membership::where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->orderBy('id')->chunkById(200, function ($rows) use (&$count) {
                foreach ($rows as $m) {
                    DB::transaction(function () use ($m, &$count) {
                        $m = Membership::whereKey($m->id)->lockForUpdate()->first();
                        if (! $m || $m->status !== 'active' || ! $m->expires_at?->isPast()) {
                            return;
                        }
                        $m->status = 'expired';
                        $m->version++;
                        $m->save();
                        $this->history($m, 'active', 'expired', 'validity period ended', null);
                        $this->offboardAccess($m, 'expired');
                        $this->audit->record([
                            'organization_id' => $m->organization_id, 'actor_id' => null, 'actor_label' => 'system',
                            'module' => 'IAM', 'page' => 'User Management', 'action' => 'expire', 'event' => 'user.expired',
                            'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                        ]);
                        $count++;
                    });
                }
            });

        return $count;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Offboarding: revoke sessions/tokens and pending invitations. History is preserved. */
    private function offboardAccess(Membership $m, string $reason, bool $revokeInvites = true): void
    {
        // Sessions are per user; only revoke if no other valid membership remains,
        // otherwise the next request re-validates context and drops this org.
        $otherValid = Membership::where('user_id', $m->user_id)->where('id', '!=', $m->id)->validNow()->exists();
        if (! $otherValid) {
            $this->sessions->revokeAllForUser((int) $m->user_id, $this->context->has() ? $this->context->userId() : null, $reason);
        }
        if ($revokeInvites) {
            Invitation::where('membership_id', $m->id)->whereNull('consumed_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    private function history(Membership $m, ?string $from, string $to, ?string $reason, ?int $actor = -1): void
    {
        DB::table('iam_status_history')->insert([
            'organization_id' => $m->organization_id, 'membership_id' => $m->id,
            'from_status' => $from, 'to_status' => $to, 'reason' => $reason ? Str::limit($reason, 495) : null,
            'actor_id' => $actor === -1 ? ($this->context->has() ? $this->context->userId() : null) : $actor,
            'created_at' => now(),
        ]);
    }

    private function assertActivatable(Membership $m): void
    {
        if ($m->expires_at && $m->expires_at->isPast()) {
            throw new DomainRuleException('Extend the expiry date before reactivating this user.', 'expires_at');
        }
        $hasRole = $m->roleAssignments()->activeNow()->whereHas('role', fn ($r) => $r->where('code', '!=', RoleService::SELF_SERVICE))->exists();
        if (! $hasRole) {
            throw new DomainRuleException('Assign at least one active role before activating this user.', 'roles');
        }
    }

    private function assertNotSelf(Membership $m, string $action): void
    {
        if ($this->context->has() && (int) $m->id === (int) $this->context->membership()->id) {
            throw new DomainRuleException("You cannot $action your own account.", 'command');
        }
    }

    /** Only super admins may create/modify/demote super admins. */
    private function assertTypeAssignable(string $type): void
    {
        if ($type === 'super_admin' && $this->context->membership()->user_type !== 'super_admin') {
            throw new DomainRuleException('Only a Super Admin can manage Super Admin accounts.', 'user_type');
        }
    }

    /** Protect the last eligible platform administrator (row locks prevent races). */
    public function assertNotLastSuperAdmin(Membership $m): void
    {
        $others = Membership::where('user_type', 'super_admin')->where('id', '!=', $m->id)
            ->validNow()->lockForUpdate()->count();
        if ($others === 0) {
            throw new DomainRuleException('This is the last active Super Admin and cannot be disabled, locked or demoted.', 'command');
        }
    }

    private function snapshot(Membership $m, UserProfile $p, $user): array
    {
        return [
            'name' => $user->name, 'user_type' => $m->user_type, 'username' => $p->username,
            'designation' => $p->designation, 'department' => $p->department, 'employee_id' => $p->employee_id,
            'phone' => $p->phone, 'remarks' => $p->remarks, 'manager_user_id' => (string) $p->manager_user_id,
            'starts_at' => (string) $m->starts_at, 'expires_at' => (string) $m->expires_at,
        ];
    }
}

<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Models\Invitation;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Services\Queries;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Services\ScopeService;
use EstateOS\IAM\Services\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public const FILTERS = ['q', 'type', 'status', 'role_id', 'location', 'mfa', 'last_login', 'expiry', 'effective_from', 'effective_to',
        'expires_from', 'expires_to', 'created_by', 'sort', 'dir', 'per_page', 'page'];

    public function index(Request $request, Queries $queries)
    {
        $filters = $request->only(self::FILTERS);

        return $this->page('users', [
            'filters' => (object) $filters,
            'users' => $queries->usersPage($this->me(), $filters),
            'options' => [
                'types' => $this->userTypes(),
                'roles' => $this->assignableRoles(),
                'scope' => $this->scopeRoots(),
                'statuses' => ['active', 'pending', 'inactive', 'locked', 'suspended', 'expired', 'archived'],
                'sorts' => array_keys(Queries::USER_SORTS),
            ],
            'can' => $this->authz()->allowed(['create' => 'iam.users.create']),
            'deferred' => ['import' => 'Bulk import (P2) is not available in this build.'],
        ]);
    }

    public function create()
    {
        return $this->page('users.create', [
            'options' => $this->formOptions(),
            'defaults' => ['starts_at' => now()->format('Y-m-d'), 'timezone' => 'Asia/Dhaka', 'locale' => 'en', 'user_type' => 'general'],
            'clone_from' => request()->integer('clone') ?: null,
        ]);
    }

    public function show(int $user, AuthorizationService $auth, ScopeService $scopes, SessionService $sessions, FieldPolicy $fields, Queries $queries)
    {
        $m = $this->authz()->membershipTarget($user, 'iam.users.view');
        $target = $scopes->targetForMembership($m);
        $profile = UserProfile::where('user_id', $m->user_id)->first();
        $row = (object) array_merge($m->getAttributes(), [
            'name' => $m->user->name, 'email' => $m->user->email, 'two_factor_confirmed_at' => $m->user->two_factor_confirmed_at,
            'username' => $profile?->username, 'employee_id' => $profile?->employee_id, 'phone' => $profile?->phone,
            'designation' => $profile?->designation, 'department' => $profile?->department, 'last_login_at' => $profile?->last_login_at, 'avatar_path' => null,
        ]);
        $summary = $queries->decorateUsers($this->me(), collect([$row]))[0];
        $manager = $profile?->manager_user_id ? DB::table('users')->where('id', $profile->manager_user_id)->value('name') : null;
        $summary += $fields->present($this->me(), [
            'iam.user.remarks' => ['remarks', $profile?->remarks],
            'iam.user.manager' => ['manager', $manager],
            'iam.user.last_login_ip' => ['last_login_ip', $profile?->last_login_ip],
        ]);

        $canSeeSessions = $this->authz()->can('iam.sessions.view', $target);
        $assignments = $m->roleAssignments()->with('role')->orderByDesc('id')->get()->map(fn ($a) => [
            'id' => $a->id, 'role' => $a->role->name, 'role_id' => $a->role_id, 'code' => $a->role->code,
            'self_service' => $a->role->code === RoleService::SELF_SERVICE,
            'scope' => $scopes->describe($this->org(), (int) $a->scope_set_id),
            'starts_at' => $a->starts_at?->toIso8601String(), 'expires_at' => $a->expires_at?->toIso8601String(),
            'revoked_at' => $a->revoked_at?->toIso8601String(), 'reason' => $a->reason,
            'active' => ! $a->revoked_at && $a->starts_at->isPast() && (! $a->expires_at || $a->expires_at->isFuture()),
        ]);

        $status = $m->displayStatus();
        $can = fn (string $key) => $this->authz()->can($key, $target);
        $self = (int) $m->id === (int) $this->me()->id;
        $actions = [
            'edit' => $can('iam.users.edit'),
            'activate' => ! $self && $can('iam.users.activate') && in_array($m->status, ['pending', 'inactive', 'suspended', 'expired'], true),
            'deactivate' => ! $self && $can('iam.users.deactivate') && in_array($m->status, ['active', 'pending'], true),
            'suspend' => ! $self && $can('iam.users.suspend') && $m->status === 'active',
            'archive' => ! $self && $can('iam.users.archive') && in_array($m->status, ['pending', 'inactive', 'suspended', 'expired'], true),
            'lock' => ! $self && $can('iam.users.lock') && ! $m->isLocked() && $m->status !== 'archived',
            'unlock' => ! $self && $can('iam.users.unlock') && $m->locked_at !== null,
            'invite' => $can('iam.users.invite') && $m->status === 'pending',
            'reset-password' => ! $self && $can('iam.users.reset-password') && $m->status === 'active',
            'revoke-sessions' => $can('iam.users.revoke-sessions'),
            'clone' => $can('iam.users.clone') && $this->authz()->can('iam.users.create'),
            'assign' => ! $self && $can('iam.roles.assign'),
            'unassign' => ! $self && $can('iam.roles.unassign'),
            'mfa_reset' => ! $self && $can('iam.mfa-policy.reset') && $m->user->two_factor_confirmed_at !== null,
        ];

        return $this->page('users.detail', [
            'user' => $summary + [
                'organization_status' => $status,
                'lock' => $m->locked_at ? ['at' => $m->locked_at->toIso8601String(), 'until' => $m->locked_until?->toIso8601String(), 'reason' => $m->lock_reason] : null,
                'email_verified' => $m->user->email_verified_at !== null,
                'is_self' => $self,
                'created_at' => $m->created_at?->toIso8601String(),
                'created_by' => $m->created_by ? DB::table('users')->where('id', $m->created_by)->value('name') : null,
                'updated_at' => $m->updated_at?->toIso8601String(),
                'password_changed_at' => $profile?->password_changed_at?->toIso8601String(),
                'pending_invitation' => Invitation::where('membership_id', $m->id)->whereNull('consumed_at')->whereNull('revoked_at')->where('expires_at', '>', now())->exists(),
            ],
            'assignments' => $assignments,
            'directGrants' => $m->directGrants()->with('permission')->orderByDesc('id')->limit(50)->get()->map(fn ($g) => [
                'id' => $g->id, 'key' => $g->permission->key, 'effect' => $g->effect, 'reason' => $g->reason,
                'expires_at' => $g->expires_at?->toIso8601String(), 'revoked_at' => $g->revoked_at?->toIso8601String(),
            ]),
            'sessions' => $canSeeSessions ? $sessions->liveQuery($this->org(), (int) $m->user_id)->orderByDesc('m.last_seen_at')
                ->get(['m.session_hash', 'm.ip_address', 'm.device', 'm.authenticated_at', 'm.last_seen_at'])
                ->map(fn ($s) => ['id' => $s->session_hash, 'ip' => $s->ip_address, 'device' => $s->device, 'authenticated_at' => $s->authenticated_at, 'last_seen_at' => $s->last_seen_at]) : null,
            'activity' => DB::table('iam_audit_logs')->where('organization_id', $this->org())
                ->where(fn ($w) => $w->where(fn ($x) => $x->where('subject_type', 'membership')->where('subject_id', $m->id))->orWhere('actor_id', $m->user_id))
                ->orderByDesc('id')->limit(25)->get(['id', 'event', 'action', 'actor_label', 'subject_label', 'outcome', 'reason', 'created_at']),
            'statusHistory' => DB::table('iam_status_history as h')->leftJoin('users as u', 'u.id', '=', 'h.actor_id')
                ->where('h.membership_id', $m->id)->orderByDesc('h.id')->get(['h.from_status', 'h.to_status', 'h.reason', 'h.created_at', 'u.name as actor']),
            'actions' => $actions,
            'options' => $actions['assign'] ? ['roles' => $this->assignableRoles(), 'scope' => $this->scopeRoots()] : null,
        ]);
    }

    public function edit(int $user, ScopeService $scopes, FieldPolicy $fields)
    {
        $m = $this->authz()->membershipTarget($user, 'iam.users.view', 'iam.users.edit');
        $profile = UserProfile::firstOrNew(['user_id' => $m->user_id]);
        $modes = [];
        foreach (array_keys(FieldPolicy::registry()) as $k) {
            $modes[$k] = $fields->mode($this->me(), $k);
        }
        $values = [
            'name' => $m->user->name, 'email' => $m->user->email, 'username' => $profile->username,
            'designation' => $profile->designation, 'department' => $profile->department,
            'user_type' => $m->user_type, 'starts_at' => $m->starts_at?->format('Y-m-d'), 'expires_at' => $m->expires_at?->format('Y-m-d'),
        ] + $fields->present($this->me(), [
            'iam.user.employee_id' => ['employee_id', $profile->employee_id],
            'iam.user.phone' => ['phone', $profile->phone],
            'iam.user.remarks' => ['remarks', $profile->remarks],
            'iam.user.manager' => ['manager_user_id', $profile->manager_user_id],
        ]);

        return $this->page('users.edit', [
            'membershipId' => $m->id,
            'version' => $m->version,
            'values' => $values,
            'fieldModes' => $modes,
            'isSelf' => (int) $m->id === (int) $this->me()->id,
            'options' => $this->formOptions(),
        ]);
    }

    private function formOptions(): array
    {
        $managers = app(Queries::class)->usersQuery($this->me(), ['status' => 'active'])
            ->orderBy('u.name')->limit(200)->get(['u.id', 'u.name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name]);

        return [
            'types' => $this->userTypes(),
            'roles' => $this->assignableRoles(),
            'scope' => $this->scopeRoots(),
            'managers' => $managers,
            'departments' => ['Operations', 'Finance', 'Accounts', 'Facilities', 'Leasing', 'Maintenance', 'Human Resources', 'IT', 'Management'],
            'timezones' => ['Asia/Dhaka', 'UTC', 'Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'America/New_York'],
            'locales' => [['value' => 'en', 'label' => 'English'], ['value' => 'bn', 'label' => 'বাংলা (Bangla)']],
        ];
    }
}

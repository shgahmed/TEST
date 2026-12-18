<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Authorization\ConditionEvaluator;
use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Exceptions\StaleVersionException;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\Permission;
use EstateOS\IAM\Models\Role;
use EstateOS\IAM\Models\RoleAssignment;
use EstateOS\IAM\Models\RolePermission;
use EstateOS\IAM\Models\UserPermission;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Roles, role grants, assignments, direct grants and field rules.
 * Enforces: no self-escalation, delegable-authority limits, protected roles,
 * last super admin protection, optimistic versions and atomic audit.
 */
class RoleService
{
    public const SELF_SERVICE = 'self_service';

    public const SUPER_ADMIN = 'super_admin';

    public function __construct(
        private readonly IamContext $context,
        private readonly AuthorizationService $auth,
        private readonly ScopeService $scopes,
        private readonly ConditionEvaluator $conditions,
        private readonly FieldPolicy $fields,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
        private readonly NotificationService $notifications,
    ) {}

    public function create(array $data): Role
    {
        $org = $this->context->organizationId();

        return DB::transaction(function () use ($data, $org) {
            $code = Str::slug($data['code'] ?? $data['name'], '_');
            if (Role::forOrganization($org)->where('code', $code)->exists()) {
                throw new DomainRuleException('A role with this code already exists.', 'code');
            }
            $role = Role::create([
                'organization_id' => $org, 'code' => $code, 'name' => $data['name'],
                'description' => $data['description'] ?? null, 'status' => 'active',
                'created_by' => $this->context->userId(), 'updated_by' => $this->context->userId(),
            ]);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Role Setup', 'action' => 'create', 'event' => 'role.created',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name,
                'after' => $role->only(['code', 'name', 'description']),
            ]);

            return $role;
        });
    }

    public function update(Role $role, array $data, int $expectedVersion): Role
    {
        $this->assertEditable($role);

        return DB::transaction(function () use ($role, $data, $expectedVersion) {
            $role = Role::whereKey($role->id)->lockForUpdate()->firstOrFail();
            if ($role->version !== $expectedVersion) {
                throw new StaleVersionException;
            }
            $before = $role->only(['name', 'description', 'status']);
            $role->fill(array_intersect_key($data, array_flip(['name', 'description', 'status'])));
            if ($role->status === 'archived') {
                throw new DomainRuleException('Use the archive action to archive a role.', 'status');
            }
            $role->version++;
            $role->updated_by = $this->context->userId();
            $role->save();
            $this->bumpPermissionVersion();
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Role Setup', 'action' => 'edit', 'event' => 'role.updated',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name,
                'before' => $before, 'after' => $role->only(['name', 'description', 'status']), 'reason' => $data['reason'] ?? null,
            ]);

            return $role;
        });
    }

    public function archive(Role $role, string $reason): Role
    {
        $this->assertEditable($role);

        return DB::transaction(function () use ($role, $reason) {
            $role = Role::whereKey($role->id)->lockForUpdate()->firstOrFail();
            if (RoleAssignment::where('role_id', $role->id)->activeNow()->exists()) {
                throw new DomainRuleException('Unassign all members before archiving this role.', 'role');
            }
            $role->status = 'archived';
            $role->version++;
            $role->save();
            $this->bumpPermissionVersion();
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Role Setup', 'action' => 'archive', 'event' => 'role.archived',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name, 'reason' => $reason,
            ]);

            return $role;
        });
    }

    /** Clone into a tenant-owned, editable role (permission grants only; never assignments). */
    public function cloneRole(Role $source, array $data): Role
    {
        $org = $this->context->organizationId();
        $keys = $source->permissions()->with('permission')->get()->where('effect', 'allow')->pluck('permission.key')->all();
        if ($v = $this->auth->delegationViolations($this->context->membership(), $keys, [])) {
            throw new DomainRuleException('You cannot clone a role that grants permissions you do not hold organization-wide ('.count($v).' permissions).', 'role');
        }

        return DB::transaction(function () use ($source, $data, $org) {
            $role = $this->create(['name' => $data['name'], 'code' => $data['code'] ?? null, 'description' => $data['description'] ?? "Clone of {$source->name}"]);
            foreach ($source->permissions as $rp) {
                RolePermission::create(['role_id' => $role->id, 'permission_id' => $rp->permission_id, 'effect' => $rp->effect, 'conditions' => $rp->conditions]);
            }
            DB::table('iam_field_permissions')->where('role_id', $source->id)->where('organization_id', $org)->get()
                ->each(fn ($f) => DB::table('iam_field_permissions')->insert(['organization_id' => $org, 'role_id' => $role->id, 'field_key' => $f->field_key, 'mode' => $f->mode, 'created_at' => now(), 'updated_at' => now()]));
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Role Setup', 'action' => 'clone', 'event' => 'role.cloned',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name,
                'after' => ['source_role_id' => $source->id],
            ]);

            return $role;
        });
    }

    /**
     * Assign a role with its own data scope to a membership.
     * $checkAuthority=false only for the bootstrap/seed path and the self-service baseline.
     */
    public function assign(Membership $m, int $roleId, array $scope, ?string $startsAt, ?string $expiresAt, ?string $reason, bool $notify = true, bool $checkAuthority = true): RoleAssignment
    {
        $org = (int) $m->organization_id;
        $role = Role::forOrganization($org)->where('status', 'active')->find($roleId)
            ?? throw new DomainRuleException('Role not found or inactive.', 'role_id');
        $actor = $this->context->has() ? $this->context->membership() : null;

        if ($checkAuthority) {
            if (! $actor || (int) $actor->organization_id !== $org) {
                throw new DomainRuleException('Invalid organization context.');
            }
            if ((int) $actor->id === (int) $m->id) {
                throw new DomainRuleException('You cannot change your own role assignments.', 'role_id');
            }
            if ($role->code === self::SELF_SERVICE) {
                throw new DomainRuleException('The self-service role is managed automatically.', 'role_id');
            }
            if ($role->code === self::SUPER_ADMIN && ($actor->user_type !== 'super_admin' || $m->user_type !== 'super_admin')) {
                throw new DomainRuleException('Only a Super Admin can assign the Super Admin role, and only to Super Admin users.', 'role_id');
            }
        }
        $entries = $this->scopes->normalize($org, $scope);
        if ($checkAuthority) {
            $keys = RolePermission::where('role_id', $role->id)->where('effect', 'allow')
                ->join('iam_permissions', 'iam_permissions.id', '=', 'iam_role_permissions.permission_id')->pluck('iam_permissions.key')->all();
            $violations = $this->auth->delegationViolations($actor, $keys, array_map(fn ($e) => ['type' => $e['type'], 'id' => $e['id']], $entries));
            if ($violations) {
                throw new DomainRuleException('This role grants '.count($violations).' permission(s) beyond your own authority for the selected scope (e.g. '.$violations[0].').', 'role_id');
            }
        }
        $starts = $startsAt ? Carbon::parse($startsAt)->utc() : now();
        $expires = $expiresAt ? Carbon::parse($expiresAt)->utc() : null;
        if ($expires && $expires->lte($starts)) {
            throw new DomainRuleException('Assignment expiry must be after its start.', 'expires_at');
        }

        return DB::transaction(function () use ($m, $role, $entries, $starts, $expires, $reason, $notify, $actor) {
            Membership::whereKey($m->id)->lockForUpdate()->first();
            $set = $this->scopes->createSet((int) $m->organization_id, $entries, $role->name);
            $a = RoleAssignment::create([
                'organization_id' => $m->organization_id, 'membership_id' => $m->id, 'role_id' => $role->id,
                'scope_set_id' => $set->id, 'starts_at' => $starts, 'expires_at' => $expires,
                'assigned_by' => $actor ? (int) $actor->user_id : null, 'reason' => $reason,
            ]);
            $this->bumpPermissionVersion((int) $m->organization_id);
            $this->auth->forget((int) $m->id);
            $this->fields->forget();
            if ($role->code !== self::SELF_SERVICE) {
                $this->audit->record([
                    'organization_id' => $m->organization_id,
                    'module' => 'IAM', 'page' => 'Role & Permission', 'action' => 'assign', 'event' => 'role.assigned',
                    'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                    'after' => ['role' => $role->name, 'scope' => $entries, 'starts_at' => (string) $starts, 'expires_at' => (string) $expires],
                    'reason' => $reason,
                ]);
                $this->outbox->push('RoleGrantsChanged', (int) $m->organization_id, ['membership_id' => $m->id, 'role_id' => $role->id, 'change' => 'assigned']);
                if ($notify) {
                    $this->notifications->notify((int) $m->user_id, (int) $m->organization_id, 'access.role_assigned', "Role assigned: {$role->name}", $reason);
                }
            }

            return $a;
        });
    }

    public function assignSelfService(Membership $m): void
    {
        $role = Role::whereNull('organization_id')->where('code', self::SELF_SERVICE)->first();
        if (! $role || RoleAssignment::where('membership_id', $m->id)->where('role_id', $role->id)->activeNow()->exists()) {
            return;
        }
        $this->assign($m, $role->id, [['type' => 'organization', 'id' => (int) $m->organization_id, 'ownership_mode' => 'own']], null, null, 'Self-service baseline', false, false);
    }

    public function unassign(RoleAssignment $a, string $reason): void
    {
        $actor = $this->context->membership();
        if ((int) $a->membership_id === (int) $actor->id) {
            throw new DomainRuleException('You cannot change your own role assignments.', 'assignment');
        }
        $role = $a->role;
        if ($role->code === self::SELF_SERVICE) {
            throw new DomainRuleException('The self-service role is managed automatically.', 'assignment');
        }
        if ($role->code === self::SUPER_ADMIN && $actor->user_type !== 'super_admin') {
            throw new DomainRuleException('Only a Super Admin can remove the Super Admin role.', 'assignment');
        }

        DB::transaction(function () use ($a, $reason, $role) {
            $a = RoleAssignment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($a->revoked_at) {
                throw new DomainRuleException('This assignment was already removed.', 'assignment');
            }
            if ($role->code === self::SUPER_ADMIN) {
                $remaining = RoleAssignment::where('role_id', $role->id)->where('id', '!=', $a->id)->activeNow()
                    ->whereHas('membership', fn ($q) => $q->validNow())->lockForUpdate()->count();
                if ($remaining === 0) {
                    throw new DomainRuleException('This is the last active Super Admin assignment.', 'assignment');
                }
            }
            $a->revoked_at = now();
            $a->revoked_by = $this->context->userId();
            $a->save();
            $this->bumpPermissionVersion();
            $this->auth->forget((int) $a->membership_id);
            $m = $a->membership;
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Role & Permission', 'action' => 'unassign', 'event' => 'role.unassigned',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                'before' => ['role' => $role->name, 'scope' => $this->scopes->describe((int) $a->organization_id, (int) $a->scope_set_id)],
                'reason' => $reason,
            ]);
            $this->outbox->push('RoleGrantsChanged', (int) $a->organization_id, ['membership_id' => $m->id, 'role_id' => $role->id, 'change' => 'unassigned']);
            $this->notifications->notify((int) $m->user_id, (int) $m->organization_id, 'access.role_removed', "Role removed: {$role->name}", $reason, true);
        });
    }

    /** Replace the data scope of one role assignment (Data Access screen). */
    public function updateAssignmentScope(RoleAssignment $a, array $scope, string $reason): array
    {
        $actor = $this->context->membership();
        if ((int) $a->membership_id === (int) $actor->id) {
            throw new DomainRuleException('You cannot change your own data access.', 'scope');
        }
        $entries = $this->scopes->normalize((int) $a->organization_id, $scope);
        $keys = RolePermission::where('role_id', $a->role_id)->where('effect', 'allow')
            ->join('iam_permissions', 'iam_permissions.id', '=', 'iam_role_permissions.permission_id')->pluck('iam_permissions.key')->all();
        if ($v = $this->auth->delegationViolations($actor, $keys, array_map(fn ($e) => ['type' => $e['type'], 'id' => $e['id']], $entries))) {
            throw new DomainRuleException('The selected scope exceeds your own authority for this role ('.count($v).' permissions).', 'scope');
        }

        return DB::transaction(function () use ($a, $entries, $reason) {
            $a = RoleAssignment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $before = $this->scopes->describe((int) $a->organization_id, (int) $a->scope_set_id);
            $this->scopes->replaceEntries($a->scopeSet, $entries);
            $after = $this->scopes->describe((int) $a->organization_id, (int) $a->scope_set_id);
            $this->bumpPermissionVersion();
            $this->auth->forget((int) $a->membership_id);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Data Access', 'action' => 'assign', 'event' => 'scope.changed',
                'subject_type' => 'membership', 'subject_id' => $a->membership_id, 'subject_label' => $a->membership?->user?->name,
                'before' => ['scope' => $before], 'after' => ['scope' => $after], 'reason' => $reason,
            ]);
            $this->outbox->push('ScopeChanged', (int) $a->organization_id, ['assignment_id' => $a->id]);

            return $after;
        });
    }

    /**
     * Permission matrix save: role id, expected version, list of changes
     * [{key, effect: allow|deny|inherit}], validated and applied atomically.
     */
    public function configurePermissions(Role $role, int $expectedVersion, array $changes, ?string $reason): array
    {
        $this->assertEditable($role);
        $catalog = Permission::whereNull('deprecated_at')->pluck('id', 'key');
        $add = [];
        foreach ($changes as $i => $c) {
            if (! isset($catalog[$c['key'] ?? ''])) {
                throw new DomainRuleException("Unknown permission key in change #$i.", 'changes');
            }
            if (! in_array($c['effect'] ?? '', ['allow', 'deny', 'inherit'], true)) {
                throw new DomainRuleException("Invalid effect in change #$i.", 'changes');
            }
            if ($c['effect'] === 'allow') {
                $add[] = $c['key'];
            }
        }
        if ($v = $this->auth->delegationViolations($this->context->membership(), $add, [])) {
            throw new DomainRuleException('You cannot grant permissions you do not hold organization-wide: '.implode(', ', array_slice($v, 0, 5)), 'changes');
        }

        return DB::transaction(function () use ($role, $expectedVersion, $changes, $catalog, $reason) {
            $role = Role::whereKey($role->id)->lockForUpdate()->firstOrFail();
            if ($role->version !== $expectedVersion) {
                throw new StaleVersionException('This role was changed by someone else. Reload the matrix and try again.');
            }
            $before = $this->grantMap($role);
            foreach ($changes as $c) {
                $pid = $catalog[$c['key']];
                if ($c['effect'] === 'inherit') {
                    RolePermission::where('role_id', $role->id)->where('permission_id', $pid)->delete();
                } else {
                    RolePermission::updateOrCreate(['role_id' => $role->id, 'permission_id' => $pid], ['effect' => $c['effect']]);
                }
            }
            $role->version++;
            $role->updated_by = $this->context->userId();
            $role->save();
            $after = $this->grantMap($role);
            $this->bumpPermissionVersion();
            $this->auth->forget();
            $added = array_diff_assoc($after, $before);
            $removed = array_diff_key($before, $after);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Permission Matrix', 'action' => 'configure', 'event' => 'role.permissions_changed',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name,
                'before' => array_intersect_key($before, $added + $removed), 'after' => $added, 'reason' => $reason,
            ]);
            $this->outbox->push('RoleGrantsChanged', (int) $role->organization_id, ['role_id' => $role->id, 'version' => $role->version]);

            return ['version' => $role->version, 'added' => $added, 'removed' => array_keys($removed)];
        });
    }

    /** Direct allow/deny with justification and expiry (sensitive rights require expiry). */
    public function grantDirect(Membership $m, string $key, string $effect, string $reason, ?array $scope, ?string $expiresAt, ?array $conditions): UserPermission
    {
        $actor = $this->context->membership();
        if ((int) $actor->id === (int) $m->id) {
            throw new DomainRuleException('You cannot grant permissions to yourself.', 'membership_id');
        }
        $perm = Permission::whereNull('deprecated_at')->where('key', $key)->first() ?? throw new DomainRuleException('Unknown permission.', 'permission');
        if ($errors = $this->conditions->validate($conditions)) {
            throw new DomainRuleException(implode(' ', $errors), 'conditions');
        }
        $entries = $scope ? $this->scopes->normalize((int) $m->organization_id, $scope) : null;
        if ($effect === 'allow') {
            if (! $expiresAt) {
                throw new DomainRuleException('Direct allow grants must have an expiry date.', 'expires_at');
            }
            $check = $entries ? array_map(fn ($e) => ['type' => $e['type'], 'id' => $e['id']], $entries) : [];
            if ($this->auth->delegationViolations($actor, [$key], $check)) {
                throw new DomainRuleException('You cannot grant a permission beyond your own authority.', 'permission');
            }
        }
        if ($expiresAt && Carbon::parse($expiresAt)->isPast()) {
            throw new DomainRuleException('Expiry must be in the future.', 'expires_at');
        }

        return DB::transaction(function () use ($m, $perm, $effect, $reason, $entries, $expiresAt, $conditions) {
            $set = $entries ? $this->scopes->createSet((int) $m->organization_id, $entries, 'Direct grant') : null;
            $g = UserPermission::create([
                'organization_id' => $m->organization_id, 'membership_id' => $m->id, 'permission_id' => $perm->id,
                'effect' => $effect, 'scope_set_id' => $set?->id, 'conditions' => $conditions ?: null,
                'reason' => $reason, 'starts_at' => now(), 'expires_at' => $expiresAt ? Carbon::parse($expiresAt)->utc() : null,
                'granted_by' => $this->context->userId(),
            ]);
            $this->bumpPermissionVersion();
            $this->auth->forget((int) $m->id);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Permissions', 'action' => 'configure', 'event' => "permission.direct_$effect",
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user?->name,
                'after' => ['permission' => $perm->key, 'effect' => $effect, 'scope' => $entries ?? 'organization', 'expires_at' => $expiresAt, 'conditions' => $conditions],
                'reason' => $reason,
            ]);
            $this->outbox->push('RoleGrantsChanged', (int) $m->organization_id, ['membership_id' => $m->id, 'direct_grant' => $g->id]);

            return $g;
        });
    }

    public function revokeDirect(UserPermission $g, string $reason): void
    {
        if ((int) $g->membership_id === (int) $this->context->membership()->id) {
            throw new DomainRuleException('You cannot change your own direct grants.', 'grant');
        }
        DB::transaction(function () use ($g, $reason) {
            $g = UserPermission::whereKey($g->id)->lockForUpdate()->firstOrFail();
            if ($g->revoked_at) {
                throw new DomainRuleException('Already revoked.', 'grant');
            }
            $g->update(['revoked_at' => now(), 'revoked_by' => $this->context->userId()]);
            $this->bumpPermissionVersion();
            $this->auth->forget((int) $g->membership_id);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'User Permissions', 'action' => 'configure', 'event' => 'permission.direct_revoked',
                'subject_type' => 'membership', 'subject_id' => $g->membership_id, 'subject_label' => $g->membership?->user?->name,
                'before' => ['permission' => $g->permission?->key, 'effect' => $g->effect], 'reason' => $reason,
            ]);
        });
    }

    /** Field rules for a role: [fieldKey => mode|'inherit']. */
    public function configureFields(Role $role, array $modes, string $reason): void
    {
        $this->assertEditable($role);
        $registry = FieldPolicy::registry();
        DB::transaction(function () use ($role, $modes, $reason, $registry) {
            $org = $this->context->organizationId();
            $before = DB::table('iam_field_permissions')->where('organization_id', $org)->where('role_id', $role->id)->pluck('mode', 'field_key')->all();
            foreach ($modes as $field => $mode) {
                if (! isset($registry[$field]) || ! in_array($mode, ['hidden', 'masked', 'read_only', 'editable', 'inherit'], true)) {
                    throw new DomainRuleException('Invalid field rule.', 'fields');
                }
                if ($mode === 'inherit') {
                    DB::table('iam_field_permissions')->where('organization_id', $org)->where('role_id', $role->id)->where('field_key', $field)->delete();
                } else {
                    DB::table('iam_field_permissions')->updateOrInsert(
                        ['organization_id' => $org, 'role_id' => $role->id, 'membership_id' => null, 'field_key' => $field],
                        ['mode' => $mode, 'updated_by' => $this->context->userId(), 'updated_at' => now(), 'created_at' => now()],
                    );
                }
            }
            $after = DB::table('iam_field_permissions')->where('organization_id', $org)->where('role_id', $role->id)->pluck('mode', 'field_key')->all();
            $this->fields->forget();
            $this->bumpPermissionVersion();
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Field Permissions', 'action' => 'configure', 'event' => 'field_permissions.changed',
                'subject_type' => 'role', 'subject_id' => $role->id, 'subject_label' => $role->name,
                'before' => $before, 'after' => $after, 'reason' => $reason,
            ]);
        });
    }

    public function grantMap(Role $role): array
    {
        return RolePermission::where('role_id', $role->id)
            ->join('iam_permissions', 'iam_permissions.id', '=', 'iam_role_permissions.permission_id')
            ->pluck('iam_role_permissions.effect', 'iam_permissions.key')->all();
    }

    public function bumpPermissionVersion(?int $org = null): void
    {
        $org ??= $this->context->has() ? $this->context->organizationId() : null;
        if (! $org) {
            return;
        }
        DB::statement('INSERT INTO iam_permission_versions (organization_id, version, updated_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE version = version + 1, updated_at = VALUES(updated_at)', [$org, now()]);
    }

    private function assertEditable(Role $role): void
    {
        if ($role->is_protected || $role->organization_id === null) {
            throw new DomainRuleException('Protected system roles cannot be modified. Clone the role to customize it.', 'role');
        }
        if ((int) $role->organization_id !== $this->context->organizationId()) {
            abort(404);
        }
        if ($role->status === 'archived') {
            throw new DomainRuleException('Archived roles cannot be modified.', 'role');
        }
    }
}

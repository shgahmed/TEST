<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\Permission;
use EstateOS\IAM\Models\Role;
use EstateOS\IAM\Models\RoleAssignment;
use EstateOS\IAM\Models\UserPermission;
use EstateOS\IAM\Services\Queries;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Services\ScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    public function __construct(private readonly RoleService $roles) {}

    // ---------- Pages ----------

    public function index(Request $request)
    {
        $org = $this->org();
        $q = trim((string) $request->input('q'));
        $status = $request->input('status', 'active');
        $roles = Role::forOrganization($org)
            ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%$q%")->orWhere('code', 'like', "%$q%")))
            ->when(in_array($status, ['active', 'inactive', 'archived'], true), fn ($w) => $w->where('status', $status))
            ->withCount(['permissions as grant_count' => fn ($w) => $w->where('effect', 'allow')])
            ->withCount(['assignments as member_count' => fn ($w) => $w->where('organization_id', $org)->activeNow()])
            ->orderByRaw('organization_id IS NULL DESC')->orderBy('name')->get();

        return $this->page('roles', [
            'filters' => ['q' => $q, 'status' => $status],
            'roles' => $roles->map(fn ($r) => [
                'id' => $r->id, 'name' => $r->name, 'code' => $r->code, 'description' => $r->description,
                'status' => $r->status, 'protected' => $r->is_protected || ! $r->organization_id,
                'grants' => $r->grant_count, 'members' => $r->member_count, 'version' => $r->version,
                'updated_at' => $r->updated_at?->toIso8601String(),
            ]),
            'compare' => $this->compareData($request),
            'catalogSize' => Permission::whereNull('deprecated_at')->count(),
        ]);
    }

    public function show(int $role, ScopeService $scopes)
    {
        $r = Role::forOrganization($this->org())->findOrFail($role);
        $viewer = $this->me();
        $scope = app(\EstateOS\IAM\Authorization\AuthorizationService::class)->listScope($viewer, 'iam.users.view');
        $members = RoleAssignment::where('role_id', $r->id)->where('organization_id', $this->org())->whereNull('revoked_at')
            ->whereHas('membership', function ($q) use ($scope, $scopes) {
                $q->where('status', '!=', 'archived');
                $scopes->applyMembershipFilter($q->getQuery(), $scope, 'iam_memberships');
            })
            ->with('membership.user')->orderByDesc('id')->limit(200)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'membership_id' => $a->membership_id, 'name' => $a->membership->user->name, 'email' => $a->membership->user->email,
                'status' => $a->membership->displayStatus(), 'scope' => $scopes->describe($this->org(), (int) $a->scope_set_id),
                'starts_at' => $a->starts_at?->toIso8601String(), 'expires_at' => $a->expires_at?->toIso8601String(),
                'self' => (int) $a->membership_id === (int) $this->me()->id,
            ]);
        $grants = $r->permissions()->with('permission')->get()->map(fn ($g) => [
            'key' => $g->permission->key, 'label' => $g->permission->label, 'effect' => $g->effect, 'module' => $g->permission->module, 'page' => $g->permission->page,
        ])->sortBy('key')->values();

        return $this->page('roles.detail', [
            'role' => [
                'id' => $r->id, 'name' => $r->name, 'code' => $r->code, 'description' => $r->description, 'status' => $r->status,
                'protected' => $r->is_protected || ! $r->organization_id, 'version' => $r->version,
                'self_service' => $r->code === RoleService::SELF_SERVICE,
            ],
            'members' => $members,
            'grants' => $grants,
            'history' => DB::table('iam_audit_logs')->where('organization_id', $this->org())
                ->where(fn ($w) => $w->where(fn ($x) => $x->where('subject_type', 'role')->where('subject_id', $r->id))
                    ->orWhere(fn ($x) => $x->where('event', 'like', 'role.%assigned')->where('after->role', $r->name)))
                ->orderByDesc('id')->limit(30)->get(['id', 'event', 'actor_label', 'subject_label', 'reason', 'created_at']),
            'options' => ['scope' => $this->scopeRoots(), 'candidates' => $this->candidates()],
        ]);
    }

    public function matrix(Request $request)
    {
        $org = $this->org();
        $roles = Role::forOrganization($org)->where('status', '!=', 'archived')->orderByRaw('organization_id IS NULL DESC')->orderBy('name')->get();
        $selected = $roles->firstWhere('id', (int) $request->input('role')) ?? $roles->first(fn ($r) => $r->organization_id) ?? $roles->first();
        $perms = Permission::whereNull('deprecated_at')->orderBy('module')->orderBy('page')->orderBy('action')->get();

        return $this->page('permissions', [
            'roles' => $roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'protected' => $r->is_protected || ! $r->organization_id])->values(),
            'role' => $selected ? [
                'id' => $selected->id, 'name' => $selected->name, 'version' => $selected->version,
                'protected' => $selected->is_protected || ! $selected->organization_id,
                'grants' => $this->roles->grantMap($selected),
            ] : null,
            'catalog' => $perms->map(fn ($p) => [
                'key' => $p->key, 'module' => $p->module, 'page' => $p->page, 'action' => $p->action,
                'label' => $p->label, 'priority' => $p->priority, 'sensitive' => $p->is_sensitive,
            ]),
            // Keys the admin may grant (held organization-wide) — UI hint only; server re-checks.
            'delegable' => array_values(array_filter($perms->pluck('key')->all(), fn ($k) => $this->authz()->can($k, \EstateOS\IAM\Support\Target::organization($org)))),
        ]);
    }

    public function catalog()
    {
        $perms = Permission::orderBy('module')->orderBy('page')->orderBy('action')->get();
        $usage = DB::table('iam_role_permissions')->groupBy('permission_id')->selectRaw('permission_id, COUNT(*) c')->pluck('c', 'permission_id');

        return $this->page('permission-catalog', [
            'permissions' => $perms->map(fn ($p) => [
                'key' => $p->key, 'module' => $p->module, 'page' => $p->page, 'action' => $p->action, 'label' => $p->label,
                'priority' => $p->priority, 'sensitive' => $p->is_sensitive, 'source' => $p->source,
                'deprecated' => $p->deprecated_at !== null, 'roles' => (int) ($usage[$p->id] ?? 0),
            ]),
        ]);
    }

    public function userPermissions(Request $request, ScopeService $scopes)
    {
        $membership = null;
        $grants = [];
        $effective = [];
        if ($id = $request->integer('user')) {
            $m = $this->authz()->membershipTarget($id, 'iam.users.view');
            $membership = ['id' => $m->id, 'name' => $m->user->name, 'email' => $m->user->email, 'user_type' => $m->user_type, 'self' => (int) $m->id === (int) $this->me()->id];
            $grants = UserPermission::where('membership_id', $m->id)->with('permission')->orderByDesc('id')->get()->map(fn ($g) => [
                'id' => $g->id, 'key' => $g->permission->key, 'effect' => $g->effect, 'reason' => $g->reason,
                'scope' => $g->scope_set_id ? $scopes->describe($this->org(), (int) $g->scope_set_id) : [['label' => 'Entire organization']],
                'conditions' => $g->conditions, 'expires_at' => $g->expires_at?->toIso8601String(),
                'revoked_at' => $g->revoked_at?->toIso8601String(), 'created_at' => $g->created_at?->toIso8601String(),
            ]);
            $effective = $this->effective($m);
        }

        return $this->page('user-permissions', [
            'membership' => $membership,
            'grants' => $grants,
            'effective' => $effective,
            'users' => $this->candidates(),
            'catalog' => Permission::whereNull('deprecated_at')->orderBy('key')->get(['key', 'label', 'is_sensitive']),
            'options' => ['scope' => $this->scopeRoots()],
        ]);
    }

    public function fieldPermissions(Request $request)
    {
        $roles = Role::where('organization_id', $this->org())->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $selected = $roles->firstWhere('id', $request->integer('role')) ?? $roles->first();
        $current = $selected ? DB::table('iam_field_permissions')->where('organization_id', $this->org())->where('role_id', $selected->id)->pluck('mode', 'field_key') : [];

        return $this->page('field-permissions', [
            'roles' => $roles,
            'role' => $selected ? ['id' => $selected->id, 'name' => $selected->name] : null,
            'fields' => collect(FieldPolicy::registry())->map(fn ($f, $k) => ['key' => $k, 'label' => $f['label'], 'module' => $f['module'], 'mode' => $current[$k] ?? 'inherit'])->values(),
        ]);
    }

    // ---------- Commands ----------

    public function create(Request $r)
    {
        $data = $r->validate(['name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'], 'description' => ['nullable', 'string', 'max:500']]);
        $role = $this->roles->create($data);

        return $this->done('Role created. Configure its permissions in the matrix.', 'iam.roles.detail', ['role' => $role->id]);
    }

    public function edit(Request $r, int $target)
    {
        $data = $r->validate(['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500'],
            'status' => ['required', 'in:active,inactive'], 'version' => ['required', 'integer']] + $this->reasonRules(false));
        $role = Role::forOrganization($this->org())->findOrFail($target);
        $this->roles->update($role, $data, (int) $data['version']);

        return $this->done('Role updated.');
    }

    public function archive(Request $r, int $target)
    {
        $data = $r->validate($this->reasonRules());
        $role = Role::forOrganization($this->org())->findOrFail($target);
        $this->roles->archive($role, $data['reason']);

        return $this->done('Role archived.', 'iam.roles');
    }

    public function clone(Request $r, int $target)
    {
        $data = $r->validate(['name' => ['required', 'string', 'max:120'], 'code' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/']]);
        $source = Role::forOrganization($this->org())->findOrFail($target);
        $role = $this->roles->cloneRole($source, $data);

        return $this->done('Role cloned.', 'iam.roles.detail', ['role' => $role->id]);
    }

    public function compare(Request $request)
    {
        return response()->json($this->compareData($request) ?? abort(422, 'Select two roles.'));
    }

    public function assign(Request $r, int $target)
    {
        $data = $r->validate([
            'membership_id' => ['required', 'integer'],
            'scope' => ['required', 'array', 'min:1'], 'scope.*.type' => ['required', 'string'], 'scope.*.id' => ['required', 'integer'],
            'scope.*.include_descendants' => ['boolean'],
            'starts_at' => ['nullable', 'date'], 'expires_at' => ['nullable', 'date', 'after:today'],
        ] + $this->reasonRules());
        $role = Role::forOrganization($this->org())->findOrFail($target);
        $m = $this->authz()->membershipTarget((int) $data['membership_id'], 'iam.users.view', 'iam.roles.assign');
        $this->roles->assign($m, $role->id, $data['scope'], $data['starts_at'] ?? null, $data['expires_at'] ?? null, $data['reason']);

        return $this->done("Role {$role->name} assigned.");
    }

    /** target = role assignment id */
    public function unassign(Request $r, int $target)
    {
        $data = $r->validate($this->reasonRules());
        $a = RoleAssignment::where('organization_id', $this->org())->findOrFail($target);
        $this->authz()->membershipTarget((int) $a->membership_id, 'iam.users.view', 'iam.roles.unassign');
        $this->roles->unassign($a, $data['reason']);

        return $this->done('Role assignment removed.');
    }

    public function configureMatrix(Request $r)
    {
        $data = $r->validate([
            'role_id' => ['required', 'integer'], 'version' => ['required', 'integer'],
            'changes' => ['required', 'array', 'min:1', 'max:500'],
            'changes.*.key' => ['required', 'string', 'max:150'], 'changes.*.effect' => ['required', 'in:allow,deny,inherit'],
        ] + $this->reasonRules(false));
        $role = Role::forOrganization($this->org())->findOrFail($data['role_id']);
        $result = $this->roles->configurePermissions($role, (int) $data['version'], $data['changes'], $data['reason'] ?? null);

        return $this->done('Permissions saved ('.count($result['added']).' changed, '.count($result['removed']).' removed).', 'iam.permissions', ['role' => $role->id]);
    }

    public function configureUserPermission(Request $r)
    {
        $data = $r->validate([
            'operation' => ['required', 'in:grant,revoke'],
            'membership_id' => ['required_if:operation,grant', 'integer'],
            'grant_id' => ['required_if:operation,revoke', 'integer'],
            'key' => ['required_if:operation,grant', 'string', 'max:150'],
            'effect' => ['required_if:operation,grant', 'in:allow,deny'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'scope' => ['nullable', 'array'], 'scope.*.type' => ['required', 'string'], 'scope.*.id' => ['required', 'integer'],
            'conditions' => ['nullable', 'array'],
        ] + $this->reasonRules());
        if ($data['operation'] === 'revoke') {
            $g = UserPermission::where('organization_id', $this->org())->findOrFail($data['grant_id']);
            $this->authz()->membershipTarget((int) $g->membership_id, 'iam.users.view', 'iam.user-permissions.configure');
            $this->roles->revokeDirect($g, $data['reason']);

            return $this->done('Direct permission revoked.');
        }
        $m = $this->authz()->membershipTarget((int) $data['membership_id'], 'iam.users.view', 'iam.user-permissions.configure');
        $this->roles->grantDirect($m, $data['key'], $data['effect'], $data['reason'], $data['scope'] ?? null, $data['expires_at'] ?? null, $data['conditions'] ?? null);

        return $this->done('Direct '.$data['effect'].' recorded.');
    }

    public function configureFields(Request $r)
    {
        $data = $r->validate(['role_id' => ['required', 'integer'], 'fields' => ['required', 'array']] + $this->reasonRules());
        $role = Role::where('organization_id', $this->org())->findOrFail($data['role_id']);
        $this->roles->configureFields($role, $data['fields'], $data['reason']);

        return $this->done('Field permissions saved.');
    }

    // ---------- helpers ----------

    private function effective(Membership $m): array
    {
        $explain = app(\EstateOS\IAM\Authorization\AuthorizationService::class)->explain($m);
        $out = [];
        foreach ($explain as $key => $paths) {
            $deny = collect($paths)->firstWhere('effect', 'deny');
            $out[] = [
                'key' => $key,
                'result' => $deny ? 'denied' : 'allowed',
                'reason' => $deny ? 'Explicit deny ('.$deny['source_label'].')' : collect($paths)->pluck('source_label')->unique()->implode(', '),
                'conditional' => collect($paths)->contains('conditional', true),
                'paths' => $paths,
            ];
        }

        return $out;
    }

    private function candidates(): array
    {
        return app(Queries::class)->usersQuery($this->me(), [])->orderBy('u.name')->limit(300)
            ->get(['m.id', 'u.name', 'u.email'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->all();
    }

    private function compareData(Request $request): ?array
    {
        $a = $request->integer('compare_a');
        $b = $request->integer('compare_b');
        if (! $a || ! $b || ! $this->authz()->can('iam.roles.compare')) {
            return null;
        }
        $ra = Role::forOrganization($this->org())->findOrFail($a);
        $rb = Role::forOrganization($this->org())->findOrFail($b);
        $ga = $this->roles->grantMap($ra);
        $gb = $this->roles->grantMap($rb);
        $keys = array_unique(array_merge(array_keys($ga), array_keys($gb)));
        sort($keys);

        return [
            'a' => ['id' => $ra->id, 'name' => $ra->name], 'b' => ['id' => $rb->id, 'name' => $rb->name],
            'rows' => array_map(fn ($k) => ['key' => $k, 'a' => $ga[$k] ?? null, 'b' => $gb[$k] ?? null, 'same' => ($ga[$k] ?? null) === ($gb[$k] ?? null)], $keys),
        ];
    }
}

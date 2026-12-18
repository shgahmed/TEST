<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Models\Membership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read models shared by screens AND exports, so lists, counts and exports apply
 * identical tenant + data-scope filters and field policies (spec section 3).
 * Sort and filter fields are allowlisted; no raw interpolation of user input.
 */
class Queries
{
    public const USER_SORTS = ['name' => 'u.name', 'email' => 'u.email', 'status' => 'm.status', 'user_type' => 'm.user_type',
        'last_login_at' => 'p.last_login_at', 'expires_at' => 'm.expires_at', 'created_at' => 'm.created_at'];

    public function __construct(
        private readonly AuthorizationService $auth,
        private readonly ScopeService $scopes,
        private readonly FieldPolicy $fields,
    ) {}

    public static function perPage(mixed $value): int
    {
        $n = (int) ($value ?: config('iam.pagination.default', 25));

        return max(1, min($n, (int) config('iam.pagination.max', 100)));
    }

    /** Base membership query for the users list (tenant + data scope + filters). */
    public function usersQuery(Membership $viewer, array $f)
    {
        $org = (int) $viewer->organization_id;
        $now = now();
        $q = DB::table('iam_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('iam_user_profiles as p', 'p.user_id', '=', 'm.user_id')
            ->where('m.organization_id', $org);
        $this->scopes->applyMembershipFilter($q, $this->auth->listScope($viewer, 'iam.users.view'), 'm');

        if (($f['status'] ?? '') !== 'archived') {
            $q->where('m.status', '!=', 'archived');
        }
        if ($s = trim((string) ($f['q'] ?? ''))) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like)
                ->orWhere('p.employee_id', 'like', $like)->orWhere('p.username', 'like', $like));
        }
        if (in_array($f['type'] ?? null, Membership::TYPES, true)) {
            $q->where('m.user_type', $f['type']);
        }
        $lockedSql = '(m.locked_at IS NOT NULL AND (m.locked_until IS NULL OR m.locked_until > ?))';
        switch ($f['status'] ?? null) {
            case 'active':
                $q->where('m.status', 'active')->where(fn ($w) => $w->whereNull('m.expires_at')->orWhere('m.expires_at', '>', $now))->whereRaw("NOT $lockedSql", [$now]);
                break;
            case 'locked':
                $q->where('m.status', 'active')->whereRaw($lockedSql, [$now]);
                break;
            case 'expired':
                $q->where(fn ($w) => $w->where('m.status', 'expired')->orWhere(fn ($x) => $x->where('m.status', 'active')->where('m.expires_at', '<=', $now)));
                break;
            case 'pending': case 'inactive': case 'suspended': case 'archived':
                $q->where('m.status', $f['status']);
                break;
        }
        if (! empty($f['role_id'])) {
            $q->whereExists(fn ($s) => $s->from('iam_role_assignments as ra')->whereColumn('ra.membership_id', 'm.id')
                ->where('ra.role_id', (int) $f['role_id'])->whereNull('ra.revoked_at'));
        }
        if (! empty($f['location']) && preg_match('/^([a-z_]+):(\d+)$/', $f['location'], $mm)) {
            $nodes = array_map(fn ($n) => $n['type'].':'.$n['id'], $this->scopes->resolver()->descendants($org, $mm[1], (int) $mm[2]));
            $q->whereExists(fn ($s) => $s->from('iam_role_assignments as la')->join('iam_scope_entries as le', 'le.scope_set_id', '=', 'la.scope_set_id')
                ->whereColumn('la.membership_id', 'm.id')->whereNull('la.revoked_at')
                ->whereIn(DB::raw("CONCAT(le.resource_type, ':', le.resource_id)"), $nodes ?: ['-']));
        }
        if (($f['mfa'] ?? '') === 'enabled') {
            $q->whereNotNull('u.two_factor_confirmed_at');
        } elseif (($f['mfa'] ?? '') === 'disabled') {
            $q->whereNull('u.two_factor_confirmed_at');
        }
        match ($f['last_login'] ?? null) {
            'never' => $q->whereNull('p.last_login_at'),
            '7d' => $q->where('p.last_login_at', '>=', $now->copy()->subDays(7)),
            'dormant' => $q->where(fn ($w) => $w->whereNull('p.last_login_at')->orWhere('p.last_login_at', '<', $now->copy()->subDays(90))),
            default => null,
        };
        if (($f['expiry'] ?? null) === '30d') {
            $q->where('m.status', 'active')->where('m.expires_at', '>', $now)->where('m.expires_at', '<=', $now->copy()->addDays(30));
        }
        foreach (['effective_from' => ['m.starts_at', '>='], 'effective_to' => ['m.starts_at', '<='], 'expires_from' => ['m.expires_at', '>='], 'expires_to' => ['m.expires_at', '<=']] as $k => [$col, $op]) {
            if (! empty($f[$k]) && strtotime($f[$k])) {
                $q->where($col, $op, Carbon::parse($f[$k]));
            }
        }
        if (! empty($f['created_by'])) {
            $q->where('m.created_by', (int) $f['created_by']);
        }

        return $q;
    }

    public function usersPage(Membership $viewer, array $f): array
    {
        $sort = self::USER_SORTS[$f['sort'] ?? 'name'] ?? 'u.name';
        $dir = ($f['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $page = $this->usersQuery($viewer, $f)
            ->orderBy($sort, $dir)->orderBy('m.id') // stable sort
            ->select(['m.*', 'u.name', 'u.email', 'u.two_factor_confirmed_at', 'p.username', 'p.employee_id', 'p.phone', 'p.designation', 'p.department', 'p.last_login_at', 'p.avatar_path'])
            ->paginate(self::perPage($f['per_page'] ?? null))->withQueryString();

        $rows = $this->decorateUsers($viewer, collect($page->items()));

        return [
            'data' => $rows,
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem()],
        ];
    }

    public function decorateUsers(Membership $viewer, $items): array
    {
        $ids = $items->pluck('id')->all();
        $org = (int) $viewer->organization_id;
        $roles = DB::table('iam_role_assignments as a')->join('iam_roles as r', 'r.id', '=', 'a.role_id')
            ->whereIn('a.membership_id', $ids ?: [0])->whereNull('a.revoked_at')->where('r.code', '!=', RoleService::SELF_SERVICE)
            ->where(fn ($w) => $w->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))
            ->get(['a.membership_id', 'r.name', 'r.code', 'a.scope_set_id']);
        $entries = DB::table('iam_scope_entries')->whereIn('scope_set_id', $roles->pluck('scope_set_id')->unique()->all() ?: [0])
            ->where('ownership_mode', '!=', 'own')->get()->groupBy('scope_set_id');
        $resolver = $this->scopes->resolver();
        $labels = [];

        return $items->map(function ($r) use ($viewer, $roles, $entries, $resolver, $org, &$labels) {
            $mine = $roles->where('membership_id', $r->id);
            $locs = [];
            foreach ($mine as $a) {
                foreach ($entries[$a->scope_set_id] ?? [] as $e) {
                    $k = $e->resource_type.':'.$e->resource_id;
                    $locs[$k] = $labels[$k] ??= ($e->resource_type === 'organization' ? 'All properties' : ($resolver->label($org, $e->resource_type, (int) $e->resource_id) ?? '—'));
                }
            }
            $m = (new Membership)->forceFill((array) $r);
            $base = [
                'id' => (int) $r->id,
                'user_id' => (int) $r->user_id,
                'name' => $r->name,
                'email' => $r->email,
                'username' => $r->username,
                'designation' => $r->designation,
                'department' => $r->department,
                'user_type' => $r->user_type,
                'status' => $m->displayStatus(),
                'raw_status' => $r->status,
                'roles' => $mine->pluck('name')->unique()->values()->all(),
                'locations' => array_values(array_unique($locs)),
                'starts_at' => $r->starts_at ? Carbon::parse($r->starts_at)->toIso8601String() : null,
                'expires_at' => $r->expires_at ? Carbon::parse($r->expires_at)->toIso8601String() : null,
                'last_login_at' => $r->last_login_at ? Carbon::parse($r->last_login_at)->toIso8601String() : null,
                'mfa' => $r->two_factor_confirmed_at !== null,
                'version' => (int) $r->version,
            ];

            return $base + $this->fields->present($viewer, [
                'iam.user.employee_id' => ['employee_id', $r->employee_id],
                'iam.user.phone' => ['phone', $r->phone],
            ]);
        })->values()->all();
    }

    public function auditQuery(int $org, array $f, bool $permissionOnly = false)
    {
        $q = DB::table('iam_audit_logs as l')->where('l.organization_id', $org);
        if ($permissionOnly) {
            $q->where(fn ($w) => $w->where('l.event', 'like', 'role.%')->orWhere('l.event', 'like', 'permission.%')
                ->orWhere('l.event', 'like', 'scope.%')->orWhere('l.event', 'like', 'field_permissions.%'));
        }
        if ($s = trim((string) ($f['q'] ?? ''))) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('l.actor_label', 'like', $like)->orWhere('l.subject_label', 'like', $like)
                ->orWhere('l.event', 'like', $like)->orWhere('l.correlation_id', $s));
        }
        foreach (['module', 'action', 'outcome'] as $k) {
            if (! empty($f[$k])) {
                $q->where("l.$k", (string) $f[$k]);
            }
        }
        if (! empty($f['actor_id'])) {
            $q->where('l.actor_id', (int) $f['actor_id']);
        }
        $this->applyRange($q, 'l.created_at', $f);

        return $q;
    }

    public function loginQuery(int $org, array $f)
    {
        $q = DB::table('iam_login_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.organization_id', $org);
        if (! empty($f['event'])) {
            $q->where('e.event', (string) $f['event']);
        }
        if ($s = trim((string) ($f['q'] ?? ''))) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s).'%';
            $q->where(fn ($w) => $w->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like)->orWhere('e.ip_address', 'like', $like));
        }
        $this->applyRange($q, 'e.created_at', $f);

        return $q;
    }

    public function applyRange($q, string $col, array $f): void
    {
        $range = $f['range'] ?? '7d';
        if ($range === 'custom') {
            if (! empty($f['from']) && strtotime($f['from'])) {
                $q->where($col, '>=', Carbon::parse($f['from'])->startOfDay());
            }
            if (! empty($f['to']) && strtotime($f['to'])) {
                $q->where($col, '<=', Carbon::parse($f['to'])->endOfDay());
            }

            return;
        }
        $days = ['today' => 0, '7d' => 7, '30d' => 30, '90d' => 90][$range] ?? 7;
        $q->where($col, '>=', $days === 0 ? now()->startOfDay() : now()->subDays($days));
    }

    /** @return array{0:list<string>,1:iterable<list<mixed>>} */
    public function exportRows(string $type, Membership $viewer, array $f): array
    {
        $org = (int) $viewer->organization_id;

        return match ($type) {
            'users' => [
                array_values(array_filter(['Name', 'Email', 'Username', 'User type', 'Status', 'Roles', 'Data access', 'Effective', 'Expiry', 'Last login', 'MFA',
                    $this->fields->mode($viewer, 'iam.user.employee_id') !== 'hidden' ? 'Employee ID' : null,
                    $this->fields->mode($viewer, 'iam.user.phone') !== 'hidden' ? 'Mobile' : null])),
                (function () use ($viewer, $f) {
                    $q = $this->usersQuery($viewer, $f)->orderBy('u.name')->orderBy('m.id')
                        ->select(['m.*', 'u.name', 'u.email', 'u.two_factor_confirmed_at', 'p.username', 'p.employee_id', 'p.phone', 'p.designation', 'p.department', 'p.last_login_at', 'p.avatar_path']);
                    $withEmployee = $this->fields->mode($viewer, 'iam.user.employee_id') !== 'hidden';
                    $withPhone = $this->fields->mode($viewer, 'iam.user.phone') !== 'hidden';
                    foreach ($q->cursor()->chunk(200) as $chunk) {
                        foreach ($this->decorateUsers($viewer, $chunk) as $r) {
                            // Fixed column positions: empty values stay as empty cells, hidden fields are dropped as whole columns.
                            $row = [
                                $r['name'], $r['email'], $r['username'] ?? '', $r['user_type'], $r['status'], implode('; ', $r['roles']),
                                implode('; ', $r['locations']), $r['starts_at'] ?? '', $r['expires_at'] ?? '', $r['last_login_at'] ?? '', $r['mfa'] ? 'Enabled' : 'Disabled',
                            ];
                            if ($withEmployee) {
                                $row[] = $r['employee_id'] ?? '';
                            }
                            if ($withPhone) {
                                $row[] = $r['phone'] ?? '';
                            }
                            yield $row;
                        }
                    }
                })(),
            ],
            'audit-logs', 'permission-history' => [
                ['Time (UTC)', 'Actor', 'Module', 'Page', 'Action', 'Event', 'Subject', 'Outcome', 'Reason', 'IP', 'Correlation ID'],
                (function () use ($org, $f, $type) {
                    foreach ($this->auditQuery($org, $f, $type === 'permission-history')->orderByDesc('l.id')->cursor() as $l) {
                        yield [$l->created_at, $l->actor_label, $l->module, $l->page, $l->action, $l->event, $l->subject_label, $l->outcome, $l->reason, $l->ip_address, $l->correlation_id];
                    }
                })(),
            ],
            'login-history' => [
                ['Time (UTC)', 'User', 'Email', 'Event', 'Reason', 'IP', 'Device'],
                (function () use ($org, $f) {
                    foreach ($this->loginQuery($org, $f)->orderByDesc('e.id')->select(['e.*', 'u.name', 'u.email'])->cursor() as $e) {
                        yield [$e->created_at, $e->name, $e->email, $e->event, $e->reason, $e->ip_address, $e->device];
                    }
                })(),
            ],
            'reports.security' => [
                ['Name', 'Email', 'User type', 'Status', 'MFA', 'Last login', 'Expiry'],
                (function () use ($viewer, $f) {
                    foreach ($this->usersQuery($viewer, $f)->orderBy('u.name')->select(['m.*', 'u.name', 'u.email', 'u.two_factor_confirmed_at', 'p.last_login_at'])->cursor() as $r) {
                        $m = (new Membership)->forceFill((array) $r);
                        yield [$r->name, $r->email, $r->user_type, $m->displayStatus(), $r->two_factor_confirmed_at ? 'Enabled' : 'Disabled', $r->last_login_at, $r->expires_at];
                    }
                })(),
            ],
            'reports.roles' => [
                ['Role', 'System', 'Active members', 'Allows', 'Denies'],
                (function () use ($org) {
                    $roles = \EstateOS\IAM\Models\Role::forOrganization($org)->where('status', 'active')->where('code', '!=', RoleService::SELF_SERVICE)
                        ->withCount(['assignments as members' => fn ($q) => $q->where('organization_id', $org)->activeNow()])
                        ->withCount(['permissions as allows' => fn ($q) => $q->where('effect', 'allow')])
                        ->withCount(['permissions as denies' => fn ($q) => $q->where('effect', 'deny')])
                        ->orderBy('name')->get();
                    foreach ($roles as $r) {
                        yield [$r->name, ($r->is_protected || ! $r->organization_id) ? 'Yes' : 'No', $r->members, $r->allows, $r->denies];
                    }
                })(),
            ],
            'reports.users' => [
                ['User', 'Email', 'Permission', 'Result', 'Granted by'],
                (function () use ($viewer, $f) {
                    // Only a user inside the requester's own data scope can be reported on.
                    $id = (int) ($f['user'] ?? 0);
                    $m = $id && $this->usersQuery($viewer, [])->where('m.id', $id)->exists() ? Membership::find($id) : null;
                    if (! $m) {
                        return;
                    }
                    foreach (app(AuthorizationService::class)->explain($m) as $key => $paths) {
                        $deny = collect($paths)->firstWhere('effect', 'deny');
                        yield [$m->user->name, $m->user->email, $key, $m->invalidReason() ? 'inactive' : ($deny ? 'denied' : 'allowed'),
                            collect($paths)->map(fn ($p) => $p['effect'].' via '.$p['source_label'])->unique()->implode('; ')];
                    }
                })(),
            ],
            default => abort(404),
        };
    }
}

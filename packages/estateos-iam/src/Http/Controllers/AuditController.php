<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Models\Export;
use EstateOS\IAM\Models\Role;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\DashboardService;
use EstateOS\IAM\Services\ExportService;
use EstateOS\IAM\Services\Queries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Dashboard, audit/monitoring pages, reports and exports. */
class AuditController extends Controller
{
    public function dashboard(DashboardService $dash)
    {
        $tz = DB::table('iam_user_preferences')->where('user_id', $this->ctx()->userId())->value('timezone') ?? 'Asia/Dhaka';

        return $this->page('dashboard', [
            'metrics' => $dash->metrics($this->me(), $tz),
            'timezone' => $tz,
            'recent' => DB::table('iam_audit_logs')->where('organization_id', $this->org())->where('module', 'IAM')
                ->where('outcome', 'success')->orderByDesc('id')->limit(6)
                ->get(['id', 'event', 'action', 'actor_label', 'subject_label', 'created_at']),
            'links' => $this->authz()->allowed([
                'users' => 'iam.users.view', 'sessions' => 'iam.sessions.view', 'alerts' => 'iam.alerts.view',
                'audit' => 'iam.audit-logs.view', 'mfa' => 'iam.mfa-policy.view',
            ]),
        ]);
    }

    public function auditLogs(Request $request, Queries $queries)
    {
        return $this->auditPage('audit-logs', $request, $queries, false);
    }

    public function permissionHistory(Request $request, Queries $queries)
    {
        return $this->auditPage('permission-history', $request, $queries, true);
    }

    public function loginHistory(Request $request, Queries $queries)
    {
        $f = $request->only(['q', 'event', 'range', 'from', 'to']);
        $page = $queries->loginQuery($this->org(), $f)->orderByDesc('e.id')
            ->select(['e.id', 'e.event', 'e.reason', 'e.ip_address', 'e.device', 'e.created_at', 'u.name', 'u.email'])
            ->paginate(Queries::perPage($request->input('per_page')))->withQueryString();

        return $this->page('login-history', [
            'filters' => (object) $f,
            'events' => $this->paged($page),
        ]);
    }

    public function export(Request $request, ExportService $exports, string $type)
    {
        $filters = $request->only(['q', 'module', 'action', 'outcome', 'event', 'range', 'from', 'to', 'type', 'status', 'mfa', 'last_login', 'user']);
        $exports->request($type, $filters);

        return $this->done('Export queued. Download it from the Exports menu when it is ready.');
    }

    /** Signed, expiring link; re-authorized at download time; audited. */
    public function download(Request $request, string $export, AuditLogger $audit)
    {
        $e = Export::where('organization_id', $this->org())->where('requested_by', $this->ctx()->userId())->findOrFail($export);
        abort_unless($e->status === 'ready' && $e->expires_at?->isFuture(), 410, 'This export has expired.');
        $this->authz()->ensure($e->permission);
        $audit->record([
            'module' => 'IAM', 'page' => 'Exports', 'action' => 'download', 'event' => 'export.downloaded',
            'subject_type' => 'export', 'subject_label' => $e->type, 'after' => ['rows' => $e->row_count],
        ]);

        return Storage::disk(config('iam.exports.disk'))->download($e->path, "estateos-{$e->type}-".$e->created_at->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function reportUsers(Request $request, Queries $queries, \EstateOS\IAM\Authorization\AuthorizationService $auth, \EstateOS\IAM\Services\ScopeService $scopes)
    {
        $selected = null;
        $rows = [];
        if ($id = $request->integer('user')) {
            $m = $this->authz()->membershipTarget($id, 'iam.users.view');
            $selected = ['id' => $m->id, 'name' => $m->user->name, 'email' => $m->user->email, 'user_type' => $m->user_type, 'status' => $m->displayStatus()];
            foreach ($auth->explain($m) as $key => $paths) {
                $deny = collect($paths)->firstWhere('effect', 'deny');
                $rows[] = [
                    'key' => $key,
                    'result' => $m->invalidReason() ? 'inactive' : ($deny ? 'denied' : 'allowed'),
                    'sources' => collect($paths)->map(fn ($p) => $p['effect'].' via '.$p['source_label'])->unique()->values(),
                    'scope' => collect($paths)->flatMap(fn ($p) => $p['scope'])->map(fn ($e) => $e['type'] === 'organization'
                        ? ($e['ownership'] === 'own' ? 'Own records' : 'Entire organization')
                        : ($scopes->resolver()->label($this->org(), $e['type'], $e['id']) ?? $e['type']))->unique()->values(),
                    'conditional' => collect($paths)->contains('conditional', true),
                ];
            }
        }

        return $this->page('reports.users', [
            'users' => $queries->usersQuery($this->me(), [])->orderBy('u.name')->limit(300)->get(['m.id', 'u.name', 'u.email']),
            'selected' => $selected,
            'rows' => $rows,
        ]);
    }

    public function reportRoles()
    {
        $org = $this->org();
        $roles = Role::forOrganization($org)->where('status', 'active')->where('code', '!=', 'self_service')
            ->withCount(['assignments as members' => fn ($q) => $q->where('organization_id', $org)->activeNow()])
            ->withCount(['permissions as allows' => fn ($q) => $q->where('effect', 'allow')])
            ->withCount(['permissions as denies' => fn ($q) => $q->where('effect', 'deny')])
            ->orderByDesc('members')->get();

        return $this->page('reports.roles', ['roles' => $roles->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'protected' => $r->is_protected || ! $r->organization_id,
            'members' => $r->members, 'allows' => $r->allows, 'denies' => $r->denies,
            'sensitive' => DB::table('iam_role_permissions as rp')->join('iam_permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('rp.role_id', $r->id)->where('rp.effect', 'allow')->where('p.is_sensitive', true)->count(),
        ])]);
    }

    public function reportSecurity(Queries $queries)
    {
        $me = $this->me();
        $count = fn (array $f) => $queries->usersQuery($me, $f)->count();
        $list = fn (array $f) => $queries->usersQuery($me, $f)->orderBy('u.name')->limit(25)
            ->get(['m.id', 'u.name', 'u.email', 'm.user_type', 'm.expires_at', DB::raw('p.last_login_at')]);

        return $this->page('reports.security', [
            'summary' => [
                'mfa_gaps' => $count(['status' => 'active', 'mfa' => 'disabled']),
                'privileged_mfa_gaps' => $queries->usersQuery($me, ['status' => 'active', 'mfa' => 'disabled'])->whereIn('m.user_type', ['super_admin', 'admin'])->count(),
                'dormant' => $count(['status' => 'active', 'last_login' => 'dormant']),
                'expiring' => $count(['expiry' => '30d']),
                'failed_7d' => DB::table('iam_login_events')->where('organization_id', $this->org())->where('event', 'login_failed')->where('created_at', '>=', now()->subDays(7))->count(),
            ],
            'mfaGaps' => $list(['status' => 'active', 'mfa' => 'disabled']),
            'dormant' => $list(['status' => 'active', 'last_login' => 'dormant']),
            'expiring' => $list(['expiry' => '30d']),
        ]);
    }

    private function auditPage(string $pageId, Request $request, Queries $queries, bool $permissionOnly)
    {
        $f = $request->only(['q', 'module', 'action', 'outcome', 'range', 'from', 'to', 'actor_id']);
        $page = $queries->auditQuery($this->org(), $f, $permissionOnly)->orderByDesc('l.id')
            ->select(['l.id', 'l.actor_label', 'l.module', 'l.page', 'l.action', 'l.event', 'l.subject_type', 'l.subject_id', 'l.subject_label',
                'l.outcome', 'l.reason', 'l.before', 'l.after', 'l.ip_address', 'l.device', 'l.correlation_id', 'l.created_at'])
            ->paginate(Queries::perPage($request->input('per_page')))->withQueryString();
        $page->getCollection()->transform(function ($l) {
            $l->before = $l->before ? AuditLogger::redact(json_decode($l->before, true)) : null;
            $l->after = $l->after ? AuditLogger::redact(json_decode($l->after, true)) : null;

            return $l;
        });

        return $this->page($pageId, [
            'filters' => (object) $f,
            'logs' => $this->paged($page),
            'options' => [
                'modules' => DB::table('iam_audit_logs')->where('organization_id', $this->org())->distinct()->orderBy('module')->pluck('module'),
                'actions' => DB::table('iam_audit_logs')->where('organization_id', $this->org())->distinct()->orderBy('action')->limit(60)->pluck('action'),
            ],
        ]);
    }

    private function paged($page): array
    {
        return [
            'data' => $page->items(),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
        ];
    }
}

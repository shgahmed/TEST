<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\SecurityAlert;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\DashboardService;
use EstateOS\IAM\Services\Queries;
use EstateOS\IAM\Services\ScopeService;
use EstateOS\IAM\Services\SecurityPolicyService;
use EstateOS\IAM\Services\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Security overview, typed policy screens, sessions, alerts. */
class SecurityController extends Controller
{
    /** page id => policy keys edited on that page */
    public const POLICY_PAGES = [
        'password-policy' => ['password', 'lockout'],
        'mfa-policy' => ['mfa'],
        'ip-rules' => ['ip_rules'],
        'settings.account' => ['account', 'session'],
        'settings.auth' => ['auth'],
        'settings.notifications' => ['notifications'],
        'settings.retention' => ['retention'],
        'settings.user-types' => ['user_types'],
    ];

    public function __construct(private readonly SecurityPolicyService $policies) {}

    public function overview(DashboardService $dash)
    {
        $metrics = $dash->metrics($this->me(), $this->timezone());

        return $this->page('security', [
            'metrics' => $metrics,
            'alerts' => SecurityAlert::where('organization_id', $this->org())->where('status', '!=', 'resolved')->latest()->limit(10)->get(),
            'recentFailures' => DB::table('iam_login_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.organization_id', $this->org())->where('e.event', 'login_failed')
                ->orderByDesc('e.id')->limit(10)->get(['e.created_at', 'e.reason', 'e.ip_address', 'u.name']),
        ]);
    }

    public function policyPage(string $pageId)
    {
        $keys = self::POLICY_PAGES[$pageId];
        $policies = [];
        foreach ($keys as $k) {
            $policies[$k] = $this->policies->load($this->org(), $k);
        }
        $extra = [];
        if ($pageId === 'mfa-policy') {
            $extra['withoutMfa'] = app(Queries::class)->usersQuery($this->me(), ['status' => 'active', 'mfa' => 'disabled'])
                ->orderByRaw("FIELD(m.user_type, 'super_admin', 'admin') DESC")->orderBy('u.name')->limit(50)
                ->get(['m.id', 'u.name', 'u.email', 'm.user_type']);
            $extra['withMfa'] = app(Queries::class)->usersQuery($this->me(), ['status' => 'active', 'mfa' => 'enabled'])
                ->orderBy('u.name')->limit(100)->get(['m.id', 'u.name', 'u.email', 'm.user_type']);
        }
        if ($pageId === 'settings.user-types') {
            $extra['counts'] = Membership::where('organization_id', $this->org())->where('status', '!=', 'archived')
                ->groupBy('user_type')->selectRaw('user_type, COUNT(*) c')->pluck('c', 'user_type');
            $extra['landingPages'] = ['iam.dashboard', 'iam.users', 'iam.profile', 'iam.security'];
        }
        if ($pageId === 'ip-rules') {
            $extra['currentIp'] = request()->ip();
        }

        return $this->page($pageId, ['policies' => $policies, 'extra' => $extra], 'IAM/PolicySettings');
    }

    public function configure(Request $request, string $pageId)
    {
        $data = $request->validate([
            'key' => ['required', 'in:'.implode(',', self::POLICY_PAGES[$pageId])],
            'version' => ['required', 'integer'],
            'value' => ['required', 'array'],
        ] + $this->reasonRules());
        $this->policies->save($this->org(), $data['key'], $data['value'], (int) $data['version'], $this->ctx()->userId(), $data['reason']);

        return $this->done('Policy saved.');
    }

    /** MFA reset: step-up required; privileged targets need independent approval (P1) and are refused. */
    public function mfaReset(Request $request, AuditLogger $audit, SessionService $sessions)
    {
        $data = $request->validate(['membership_id' => ['required', 'integer']] + $this->reasonRules());
        $m = $this->authz()->membershipTarget((int) $data['membership_id'], 'iam.users.view', 'iam.mfa-policy.reset');
        if ((int) $m->id === (int) $this->me()->id) {
            throw new DomainRuleException('You cannot reset your own MFA here. Use your recovery codes.', 'membership_id');
        }
        if ($m->isPrivileged()) {
            throw new DomainRuleException('MFA reset for privileged users requires independent approval, which is not available in this build. Use the documented recovery procedure.', 'membership_id');
        }
        DB::transaction(function () use ($m, $data, $audit, $sessions) {
            DB::table('users')->where('id', $m->user_id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
            $sessions->revokeAllForUser((int) $m->user_id, $this->ctx()->userId(), 'mfa_reset');
            $audit->record([
                'module' => 'IAM', 'page' => 'MFA Policy', 'action' => 'reset', 'event' => 'mfa.reset',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user->name, 'reason' => $data['reason'],
            ]);
        });
        app(\EstateOS\IAM\Services\NotificationService::class)->notify((int) $m->user_id, $this->org(), 'security.mfa_reset', 'Your MFA was reset by an administrator', $data['reason'], true);

        return $this->done('MFA reset. The user must enrol again at next sign-in.');
    }

    public function sessions(Request $request, SessionService $sessions)
    {
        $q = $sessions->liveQuery($this->org());
        // Only sessions of users inside the viewer's data scope.
        $scope = app(\EstateOS\IAM\Authorization\AuthorizationService::class)->listScope($this->me(), 'iam.sessions.view');
        $q->join('iam_memberships as mm', fn ($j) => $j->on('mm.user_id', '=', 'm.user_id')->where('mm.organization_id', $this->org()));
        app(ScopeService::class)->applyMembershipFilter($q, $scope, 'mm');
        if ($s = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('u.name', 'like', "%$s%")->orWhere('u.email', 'like', "%$s%")->orWhere('m.ip_address', 'like', "%$s%"));
        }
        $page = $q->orderByDesc('m.last_seen_at')
            ->select(['m.session_hash', 'm.ip_address', 'm.device', 'm.authenticated_at', 'm.last_seen_at', 'u.name', 'u.email', 'mm.id as membership_id', 'mm.user_type'])
            ->paginate(Queries::perPage($request->input('per_page')))->withQueryString();
        $current = SessionService::hash($request->session()->getId());

        return $this->page('sessions', [
            'filters' => ['q' => $request->input('q')],
            'sessions' => [
                'data' => collect($page->items())->map(fn ($s) => [
                    'id' => $s->session_hash, 'name' => $s->name, 'email' => $s->email, 'membership_id' => $s->membership_id, 'user_type' => $s->user_type,
                    'ip' => $s->ip_address, 'device' => $s->device, 'authenticated_at' => $s->authenticated_at, 'last_seen_at' => $s->last_seen_at,
                    'current' => $s->session_hash === $current,
                ]),
                'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            ],
        ]);
    }

    public function revokeSession(Request $request, string $target, SessionService $sessions, AuditLogger $audit)
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $target), 404);
        $data = $request->validate($this->reasonRules(false));
        $meta = DB::table('iam_session_metadata')->where('session_hash', $target)->where('organization_id', $this->org())->whereNull('revoked_at')->first();
        abort_unless($meta, 404);
        $m = Membership::where('organization_id', $this->org())->where('user_id', $meta->user_id)->firstOrFail();
        $this->authz()->membershipTarget((int) $m->id, 'iam.users.view', 'iam.sessions.revoke');
        DB::transaction(function () use ($target, $sessions, $audit, $m, $data) {
            $sessions->revokeByHash($target, $this->ctx()->userId(), 'admin_revoke');
            $audit->record([
                'module' => 'IAM', 'page' => 'Active Sessions', 'action' => 'revoke', 'event' => 'session.revoked',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $m->user->name, 'reason' => $data['reason'] ?? null,
            ]);
        });

        return $this->done('Session revoked.');
    }

    public function alerts(Request $request)
    {
        $status = $request->input('status', 'open');
        $alerts = SecurityAlert::where('organization_id', $this->org())
            ->when(in_array($status, ['open', 'acknowledged', 'resolved'], true), fn ($q) => $q->where('status', $status))
            ->leftJoin('users as su', 'su.id', '=', 'iam_security_alerts.subject_user_id')
            ->leftJoin('users as ou', 'ou.id', '=', 'iam_security_alerts.owner_id')
            ->orderByRaw("FIELD(severity, 'critical','high','medium','low')")->orderByDesc('iam_security_alerts.id')
            ->select(['iam_security_alerts.*', 'su.name as subject_name', 'ou.name as owner_name'])
            ->paginate(25)->withQueryString();

        return $this->page('alerts', ['filters' => ['status' => $status], 'alerts' => [
            'data' => $alerts->items(),
            'meta' => ['total' => $alerts->total(), 'current_page' => $alerts->currentPage(), 'last_page' => $alerts->lastPage(), 'from' => $alerts->firstItem(), 'to' => $alerts->lastItem()],
        ]]);
    }

    public function alertAction(Request $request, int $target, string $action, AuditLogger $audit)
    {
        $data = $request->validate($this->reasonRules($action === 'resolve'));
        DB::transaction(function () use ($target, $action, $data, $audit) {
            $alert = SecurityAlert::where('organization_id', $this->org())->lockForUpdate()->findOrFail($target);
            if ($alert->status === 'resolved' || ($action === 'acknowledge' && $alert->status !== 'open')) {
                throw new DomainRuleException("This alert cannot be {$action}d in its current state.", 'status');
            }
            $before = $alert->status;
            if ($action === 'acknowledge') {
                $alert->fill(['status' => 'acknowledged', 'acknowledged_at' => now(), 'owner_id' => $this->ctx()->userId()]);
            } else {
                $alert->fill(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $this->ctx()->userId(), 'resolution' => $data['reason']]);
            }
            $alert->save();
            $audit->record([
                'module' => 'IAM', 'page' => 'Security Alerts', 'action' => $action, 'event' => "alert.$action",
                'subject_type' => 'alert', 'subject_id' => $alert->id, 'subject_label' => $alert->title,
                'before' => ['status' => $before], 'after' => ['status' => $alert->status], 'reason' => $data['reason'] ?? null,
            ]);
        });

        return $this->done('Alert '.($action === 'acknowledge' ? 'acknowledged.' : 'resolved.'));
    }

    private function timezone(): string
    {
        return DB::table('iam_user_preferences')->where('user_id', $this->ctx()->userId())->value('timezone') ?? 'Asia/Dhaka';
    }
}

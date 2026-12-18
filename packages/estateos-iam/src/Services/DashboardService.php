<?php

namespace EstateOS\IAM\Services;

use Carbon\CarbonImmutable;
use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Models\Membership;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard metric definitions (spec section 10).
 * Identity metrics are organization-level and filtered by the viewer's user-list
 * scope; cache key includes tenant, scope hash and permission version.
 */
class DashboardService
{
    public function __construct(
        private readonly AuthorizationService $auth,
        private readonly ScopeService $scopes,
        private readonly SessionService $sessions,
    ) {}

    public function metrics(Membership $viewer, string $timezone): array
    {
        $org = (int) $viewer->organization_id;
        $scope = $this->auth->listScope($viewer, 'iam.users.view');
        $version = (int) DB::table('iam_permission_versions')->where('organization_id', $org)->value('version');
        $key = 'iam:dash:'.$org.':'.md5(json_encode([$scope['all'], array_keys($scope['nodes']), $viewer->user_type])).":v$version:$timezone";

        return Cache::remember($key, 60, fn () => $this->compute($viewer, $scope, $timezone) + ['generated_at' => now()->toIso8601String()]);
    }

    private function compute(Membership $viewer, array $scope, string $tz): array
    {
        $org = (int) $viewer->organization_id;
        $now = now();
        $base = fn () => tap(DB::table('iam_memberships')->where('organization_id', $org), fn ($q) => $this->scopes->applyMembershipFilter($q, $scope));

        // Mutually exclusive snapshot buckets. Locked and expired take precedence over "active".
        $lockedSql = '(locked_at IS NOT NULL AND (locked_until IS NULL OR locked_until > ?))';
        $rows = $base()->selectRaw("
            SUM(CASE WHEN status = 'active' AND (expires_at IS NULL OR expires_at > ?) AND NOT $lockedSql THEN 1 ELSE 0 END) AS active_count,
            SUM(CASE WHEN status = 'active' AND (expires_at IS NULL OR expires_at > ?) AND $lockedSql THEN 1 ELSE 0 END) AS locked_count,
            SUM(CASE WHEN status = 'expired' OR (status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?) THEN 1 ELSE 0 END) AS expired_count,
            SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_count,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) AS suspended_count,
            SUM(CASE WHEN status <> 'archived' THEN 1 ELSE 0 END) AS total_count
        ", [$now, $now, $now, $now, $now])->first();

        $total = (int) $rows->total_count;
        $pct = fn ($n) => $total ? round($n * 100 / $total, 1) : null;

        $byType = $base()->where('status', '!=', 'archived')->groupBy('user_type')->selectRaw('user_type, COUNT(*) AS c')->pluck('c', 'user_type')->map(fn ($v) => (int) $v)->all();

        // MFA coverage = enrolled eligible active human memberships / eligible active human memberships.
        $eligible = $base()->where('iam_memberships.status', 'active')
            ->where(fn ($w) => $w->whereNull('iam_memberships.expires_at')->orWhere('iam_memberships.expires_at', '>', $now))
            ->join('iam_user_profiles as p', 'p.user_id', '=', 'iam_memberships.user_id')->where('p.is_service_account', false)
            ->join('users as u', 'u.id', '=', 'iam_memberships.user_id');
        $eligibleCount = (clone $eligible)->count();
        $enrolled = (clone $eligible)->whereNotNull('u.two_factor_confirmed_at')->count();

        $expiring = $base()->where('status', 'active')->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)->where('expires_at', '<=', $now->copy()->addDays(30))->count();

        // Login trend: success/failure per local calendar day, zero-filled.
        $local = CarbonImmutable::now($tz)->startOfDay();
        $fromUtc = $local->subDays(6)->utc();
        $events = DB::table('iam_login_events')->where('organization_id', $org)
            ->whereIn('event', ['login_success', 'login_failed'])->where('created_at', '>=', $fromUtc)
            ->get(['event', 'created_at']);
        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = $local->subDays($i);
            $days[$d->format('Y-m-d')] = ['label' => $d->format('D'), 'date' => $d->format('Y-m-d'), 'success' => 0, 'failed' => 0];
        }
        foreach ($events as $e) {
            $d = CarbonImmutable::parse($e->created_at, 'UTC')->setTimezone($tz)->format('Y-m-d');
            if (isset($days[$d])) {
                $days[$d][$e->event === 'login_success' ? 'success' : 'failed']++;
            }
        }
        $todayFailed = $days[$local->format('Y-m-d')]['failed'] ?? 0;

        $openAlerts = DB::table('iam_security_alerts')->where('organization_id', $org)->where('status', '!=', 'resolved')->count();

        // Module usage: share of audited events per module, last 30 days.
        $usage = DB::table('iam_audit_logs')->where('organization_id', $org)->where('outcome', 'success')
            ->where('created_at', '>=', now()->subDays(30))->groupBy('module')
            ->selectRaw('module, COUNT(*) AS c')->orderByDesc('c')->limit(6)->pluck('c', 'module');
        $usageTotal = (int) DB::table('iam_audit_logs')->where('organization_id', $org)->where('outcome', 'success')->where('created_at', '>=', now()->subDays(30))->count();

        return [
            'kpis' => [
                'total' => $total,
                'active' => (int) $rows->active_count,
                'inactive' => (int) $rows->inactive_count,
                'locked' => (int) $rows->locked_count,
                'expired' => (int) $rows->expired_count,
                'pending' => (int) $rows->pending_count,
                'suspended' => (int) $rows->suspended_count,
                'sessions' => $this->sessions->liveQuery($org)->count(),
                'pct' => [
                    'active' => $pct((int) $rows->active_count), 'inactive' => $pct((int) $rows->inactive_count),
                    'locked' => $pct((int) $rows->locked_count), 'expired' => $pct((int) $rows->expired_count),
                ],
            ],
            'user_types' => $byType,
            'mfa' => [
                'enrolled' => $enrolled,
                'eligible' => $eligibleCount,
                'coverage' => $eligibleCount ? round($enrolled * 100 / $eligibleCount, 1) : null, // null => N/A
            ],
            'security' => ['failed_today' => $todayFailed, 'open_alerts' => $openAlerts, 'expiring_30d' => $expiring],
            'login_trend' => array_values($days),
            'action_center' => [
                'pending_users' => (int) $rows->pending_count,
                'expiring_30d' => $expiring,
                'open_alerts' => $openAlerts,
                // Access reviews are a P2 feature and not available in this build.
                'pending_reviews' => null,
            ],
            'module_usage' => ['total' => $usageTotal, 'window_days' => 30, 'rows' => $usage->map(fn ($c, $m) => [
                'module' => $m, 'count' => (int) $c, 'pct' => $usageTotal ? round($c * 100 / $usageTotal, 1) : 0,
            ])->values()->all()],
        ];
    }
}

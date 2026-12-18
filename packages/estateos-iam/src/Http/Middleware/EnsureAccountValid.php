<?php

namespace EstateOS\IAM\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\SecurityPolicyService;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * iam.account-valid — synchronous membership validity (status/expiry/lock) plus
 * IP CIDR and access-hour rules on every protected request.
 */
class EnsureAccountValid
{
    public function __construct(
        private readonly IamContext $context,
        private readonly SecurityPolicyService $policies,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next)
    {
        $m = $this->context->membership();
        if ($reason = $m->invalidReason()) {
            return $this->deny($request, $reason);
        }
        $profile = UserProfile::where('user_id', $m->user_id)->first();
        if ($profile?->is_service_account) {
            return $this->deny($request, 'service_account_interactive');
        }

        $rules = $this->policies->get((int) $m->organization_id, 'ip_rules');
        if (in_array($m->user_type, $rules['apply_to_types'] ?? [], true)) {
            if ($rules['enabled'] && $rules['allowed_cidrs'] && ! SecurityPolicyService::ipInCidrs((string) $request->ip(), $rules['allowed_cidrs'])) {
                return $this->deny($request, 'ip_not_allowed');
            }
            if ($rules['access_hours_enabled']) {
                $local = CarbonImmutable::now($rules['timezone']);
                $hm = $local->format('H:i');
                $inDays = in_array($local->dayOfWeek, $rules['access_days'], true);
                $start = $rules['access_hours_start'];
                $end = $rules['access_hours_end'];
                $inHours = $start < $end ? ($hm >= $start && $hm < $end) : ($hm >= $start || $hm < $end);
                if (! $inDays || ! $inHours) {
                    return $this->deny($request, 'outside_access_hours');
                }
            }
        }

        return $next($request);
    }

    private function deny(Request $request, string $reason)
    {
        $this->audit->record([
            'module' => 'IAM', 'page' => 'Authentication', 'action' => 'access', 'event' => 'access.denied',
            'outcome' => 'denied', 'reason' => $reason,
        ]);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Access is not available for your account right now. Contact your administrator.');
    }
}

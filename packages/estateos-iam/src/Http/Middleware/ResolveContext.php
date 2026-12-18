<?php

namespace EstateOS\IAM\Http\Middleware;

use Closure;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\SessionService;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * iam.context — resolves exactly one validated organization context from
 * server-side session state (never from client input), enforces revoked and
 * absolute-timeout sessions, and records session activity.
 */
class ResolveContext
{
    public function __construct(
        private readonly IamContext $context,
        private readonly SessionService $sessions,
    ) {}

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->guest(route('login'));
        }
        $session = $request->session();

        if ($this->sessions->isRevoked($session->getId())) {
            return $this->logout($request, 'Your session was ended. Please sign in again.');
        }
        $authAt = (int) $session->get('iam.authenticated_at', 0);
        if (! $authAt) {
            $session->put('iam.authenticated_at', $authAt = time());
        }
        if (time() - $authAt > 60 * (int) config('iam.session.absolute_minutes', 720)) {
            return $this->logout($request, 'Your session reached its maximum duration. Please sign in again.');
        }

        $orgId = (int) $session->get('iam.organization_id');
        $membership = $orgId ? Membership::where('user_id', $user->getAuthIdentifier())->where('organization_id', $orgId)->first() : null;
        if (! $membership || $membership->invalidReason()) {
            $membership = Membership::where('user_id', $user->getAuthIdentifier())->validNow()->orderBy('id')->first();
            if (! $membership) {
                return $this->logout($request, 'Your account does not have active access. Contact your administrator.');
            }
            if ($orgId && $orgId !== (int) $membership->organization_id) {
                // Context changed underneath us: rotate session id, drop stale client state.
                $session->regenerate();
            }
            $session->put('iam.organization_id', (int) $membership->organization_id);
        }

        AuditLogger::resetCorrelation($request->header('X-Correlation-Id') && preg_match('/^[0-9a-f-]{36}$/i', $request->header('X-Correlation-Id')) ? $request->header('X-Correlation-Id') : null);
        $this->context->set($user, $membership);
        $this->sessions->touch($request, (int) $user->getAuthIdentifier(), (int) $membership->organization_id);

        return $next($request);
    }

    private function logout(Request $request, string $message)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', $message);
    }
}

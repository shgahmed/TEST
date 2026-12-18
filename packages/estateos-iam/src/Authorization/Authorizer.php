<?php

namespace EstateOS\IAM\Authorization;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\ScopeService;
use EstateOS\IAM\Support\IamContext;
use EstateOS\IAM\Support\Target;

/**
 * Controller/command guard. Wraps AuthorizationService with HTTP semantics:
 * - 404 when the target is outside the viewer's tenant or data scope (no enumeration)
 * - 403 when the target is visible but the action is denied
 * Denied sensitive commands are audited with outcome "denied".
 */
class Authorizer
{
    public function __construct(
        private readonly AuthorizationService $auth,
        private readonly IamContext $context,
        private readonly ScopeService $scopes,
        private readonly AuditLogger $audit,
    ) {}

    public function ensure(string $key, ?Target $target = null, bool $auditDenied = true): void
    {
        $decision = $this->auth->decide($this->context->membership(), $key, $target);
        if ($decision->allowed) {
            return;
        }
        if ($auditDenied) {
            $this->audit->record([
                'module' => 'IAM', 'page' => 'authorization', 'action' => 'deny', 'event' => 'authorization.denied',
                'outcome' => 'denied', 'reason' => $key.' ('.$decision->reason.')',
            ]);
        }
        abort(403, 'You do not have permission to perform this action.');
    }

    public function can(string $key, ?Target $target = null): bool
    {
        return $this->auth->decide($this->context->membership(), $key, $target)->allowed;
    }

    /**
     * Resolve a membership target inside the current tenant and data scope for
     * $viewKey; 404 when invisible. Then require $actionKey (403 when denied).
     */
    public function membershipTarget(int $membershipId, string $viewKey, ?string $actionKey = null): Membership
    {
        $m = Membership::where('organization_id', $this->context->organizationId())->find($membershipId);
        if (! $m) {
            abort(404);
        }
        $target = $this->scopes->targetForMembership($m);
        if (! $this->auth->decide($this->context->membership(), $viewKey, $target)->allowed) {
            abort(404);
        }
        if ($actionKey) {
            $this->ensure($actionKey, $target);
        }

        return $m;
    }

    /** Allowed actions for a target, for UI rendering (server-computed; frontend never decides). */
    public function allowed(array $keys, ?Target $target = null): array
    {
        $out = [];
        foreach ($keys as $id => $key) {
            $out[is_int($id) ? $key : $id] = $this->can($key, $target);
        }

        return $out;
    }
}

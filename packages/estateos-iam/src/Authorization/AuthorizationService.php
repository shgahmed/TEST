<?php

namespace EstateOS\IAM\Authorization;

use EstateOS\IAM\Contracts\ScopeResolver;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\SecurityPolicyService;
use EstateOS\IAM\Support\Decision;
use EstateOS\IAM\Support\IamContext;
use EstateOS\IAM\Support\Target;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Central authorization decision point (spec section 3). Default deny.
 *
 * Evaluation order:
 *   1. membership valid (status, effective/expiry window, lock) and MFA policy
 *   2. tenant boundary (target organization == context organization)
 *   3. collect active grant paths: (role assignment -> role permission, own scope)
 *      and (direct user grant, own scope); each path keeps its OWN scope and
 *      conditions; an action from one path is never combined with another's scope
 *   4. any applicable explicit deny wins (unknown conditions on a deny => applies)
 *   5. allow only if one complete path covers the target and its conditions pass
 * Any exception => deny (fail closed).
 *
 * Grants are loaded fresh per request/job (memoized per instance), so revocations
 * take effect on the next protected request without cache invalidation races.
 */
class AuthorizationService
{
    /** @var array<int, list<array>> membership id => grant paths */
    private array $memo = [];

    private array $ancestorMemo = [];

    public function __construct(
        private readonly ScopeResolver $scopes,
        private readonly ConditionEvaluator $conditions,
        private readonly SecurityPolicyService $policies,
        private readonly IamContext $context,
    ) {}

    /** Convenience for the current request context. */
    public function can(string $key, ?Target $target = null): bool
    {
        return $this->context->has() && $this->decide($this->context->membership(), $key, $target)->allowed;
    }

    public function decide(Membership $membership, string $key, ?Target $target = null): Decision
    {
        try {
            if ($reason = $membership->invalidReason()) {
                return Decision::deny('membership_'.$reason);
            }
            if (! str_starts_with($key, 'iam.profile.') && $this->mfaRequiredButMissing($membership)) {
                return Decision::deny('mfa_enrollment_required');
            }
            if ($target && $target->organizationId !== (int) $membership->organization_id) {
                return Decision::deny('tenant_boundary');
            }

            $paths = array_values(array_filter($this->paths($membership), fn ($p) => $p['key'] === $key));
            $actor = (int) $membership->user_id;

            foreach ($paths as $p) {
                if ($p['effect'] !== 'deny') {
                    continue;
                }
                if ($this->covers($membership, $p['scope'], $target, $actor)
                    && $this->conditions->evaluate($p['conditions'], $target?->attributes ?? [], $actor, $target?->ownerUserId) !== false) {
                    return Decision::deny('explicit_deny', [$p['source']]);
                }
            }

            $tried = [];
            foreach ($paths as $p) {
                if ($p['effect'] !== 'allow') {
                    continue;
                }
                if (! $this->covers($membership, $p['scope'], $target, $actor)) {
                    $tried[] = $p['source'].':scope';

                    continue;
                }
                if ($this->conditions->evaluate($p['conditions'], $target?->attributes ?? [], $actor, $target?->ownerUserId) !== true) {
                    $tried[] = $p['source'].':condition';

                    continue;
                }

                return Decision::allow('allowed', [$p['source']]);
            }

            return Decision::deny($tried ? 'no_complete_path' : 'no_grant', $tried);
        } catch (Throwable $e) {
            report($e);

            return Decision::deny('authorization_error');
        }
    }

    public function mfaRequiredButMissing(Membership $membership): bool
    {
        if (! config('iam.mfa.enforce_privileged', true)) {
            return false;
        }
        $policy = $this->policies->get((int) $membership->organization_id, 'mfa');
        $required = $membership->isPrivileged() ? (bool) $policy['mandatory_privileged'] : (bool) $policy['mandatory_general'];
        if (! $required) {
            return false;
        }
        $confirmed = DB::table('users')->where('id', $membership->user_id)->value('two_factor_confirmed_at');

        return $confirmed === null;
    }

    /**
     * Scope filter for lists/search/counts/exports: which hierarchy nodes the
     * membership may see for $key. Returns ['all' => bool, 'nodes' => ['type:id' => true], 'none' => bool].
     */
    public function listScope(Membership $membership, string $key): array
    {
        $decision = $this->decide($membership, $key);
        if (! $decision->allowed) {
            // Page-level allow requires at least one path; scoped denies are subtracted below.
            return ['all' => false, 'nodes' => [], 'none' => true];
        }
        $org = (int) $membership->organization_id;
        $all = false;
        $nodes = [];
        $denied = [];
        foreach ($this->paths($membership) as $p) {
            if ($p['key'] !== $key || $p['conditions']) {
                continue; // conditional paths do not widen list visibility
            }
            foreach ($p['scope'] as $e) {
                if ($e['type'] === 'organization') {
                    if ($p['effect'] === 'deny') {
                        return ['all' => false, 'nodes' => [], 'none' => true];
                    }
                    $all = true;

                    continue;
                }
                $expanded = $e['desc'] ? $this->scopes->descendants($org, $e['type'], $e['id']) : [['type' => $e['type'], 'id' => $e['id']]];
                foreach ($expanded as $n) {
                    if ($p['effect'] === 'deny') {
                        $denied[$n['type'].':'.$n['id']] = true;
                    } else {
                        $nodes[$n['type'].':'.$n['id']] = true;
                    }
                }
            }
        }
        foreach (array_keys($denied) as $d) {
            unset($nodes[$d]);
        }

        return ['all' => $all && ! $denied, 'nodes' => $nodes, 'none' => ! $all && ! $nodes, 'denied' => $denied];
    }

    /**
     * Admin cannot grant permissions or scope beyond their own delegable authority.
     * Returns a list of human-readable violations (empty = OK).
     *
     * @param  list<string>  $keys
     * @param  list<array{type:string,id:int}>  $scopeEntries
     */
    public function delegationViolations(Membership $actor, array $keys, array $scopeEntries): array
    {
        $org = (int) $actor->organization_id;
        $violations = [];
        $targets = [];
        foreach ($scopeEntries ?: [['type' => 'organization', 'id' => $org]] as $e) {
            $targets[] = $e['type'] === 'organization'
                ? Target::organization($org)
                : new Target($org, [['type' => $e['type'], 'id' => (int) $e['id']]]);
        }
        foreach (array_unique($keys) as $key) {
            foreach ($targets as $t) {
                if (! $this->decide($actor, $key, $t)->allowed) {
                    $violations[] = $key;

                    break;
                }
            }
        }

        return $violations;
    }

    /** Effective permission preview with reasons, for the user-wise report and grant editors. */
    public function explain(Membership $membership): array
    {
        $out = [];
        foreach ($this->paths($membership) as $p) {
            $out[$p['key']][] = [
                'effect' => $p['effect'],
                'source' => $p['source'],
                'source_label' => $p['source_label'],
                'scope' => $p['scope'],
                'conditional' => (bool) $p['conditions'],
                'expires_at' => $p['expires_at'],
            ];
        }
        ksort($out);

        return $out;
    }

    public function forget(?int $membershipId = null): void
    {
        if ($membershipId === null) {
            $this->memo = [];
        } else {
            unset($this->memo[$membershipId]);
        }
    }

    /** @param list<array{type:string,id:int,desc:bool,ownership:string}> $scope */
    private function covers(Membership $m, array $scope, ?Target $target, int $actor): bool
    {
        if ($target === null) {
            return $scope !== [];
        }
        $org = (int) $m->organization_id;
        foreach ($scope as $e) {
            if ($e['ownership'] === 'own' && $target->ownerUserId !== $actor) {
                continue;
            }
            if ($e['type'] === 'organization' && (int) $e['id'] === $org) {
                return true;
            }
            if ($target->organizationWide) {
                continue;
            }
            foreach ($target->locations as $loc) {
                if ($loc['type'] === $e['type'] && (int) $loc['id'] === (int) $e['id']) {
                    return true;
                }
                if ($e['desc']) {
                    foreach ($this->ancestors($org, $loc['type'], (int) $loc['id']) as $a) {
                        if ($a['type'] === $e['type'] && (int) $a['id'] === (int) $e['id']) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    private function ancestors(int $org, string $type, int $id): array
    {
        return $this->ancestorMemo["$org|$type|$id"] ??= $this->scopes->ancestors($org, $type, $id);
    }

    /** @return list<array{key:string,effect:string,scope:array,conditions:?array,source:string,source_label:string,expires_at:?string}> */
    private function paths(Membership $m): array
    {
        if (isset($this->memo[$m->id])) {
            return $this->memo[$m->id];
        }
        $now = now();
        $org = (int) $m->organization_id;

        $roleRows = DB::table('iam_role_assignments as a')
            ->join('iam_roles as r', 'r.id', '=', 'a.role_id')
            ->join('iam_role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('iam_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.membership_id', $m->id)
            ->where('a.organization_id', $org)
            ->whereNull('a.revoked_at')
            ->where('a.starts_at', '<=', $now)
            ->where(fn ($w) => $w->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now))
            ->where('r.status', 'active')
            ->where(fn ($w) => $w->whereNull('r.organization_id')->orWhere('r.organization_id', $org))
            ->whereNull('p.deprecated_at')
            ->get(['p.key', 'rp.effect', 'rp.conditions', 'a.id as assignment_id', 'a.scope_set_id', 'a.expires_at', 'r.name as role_name']);

        $directRows = DB::table('iam_user_permissions as g')
            ->join('iam_permissions as p', 'p.id', '=', 'g.permission_id')
            ->where('g.membership_id', $m->id)
            ->where('g.organization_id', $org)
            ->whereNull('g.revoked_at')
            ->where('g.starts_at', '<=', $now)
            ->where(fn ($w) => $w->whereNull('g.expires_at')->orWhere('g.expires_at', '>', $now))
            ->whereNull('p.deprecated_at')
            ->get(['p.key', 'g.effect', 'g.conditions', 'g.id as grant_id', 'g.scope_set_id', 'g.expires_at']);

        $setIds = $roleRows->pluck('scope_set_id')->merge($directRows->pluck('scope_set_id'))->filter()->unique()->all();
        $entries = [];
        if ($setIds) {
            foreach (DB::table('iam_scope_entries as e')->join('iam_scope_sets as s', 's.id', '=', 'e.scope_set_id')
                ->whereIn('e.scope_set_id', $setIds)->where('s.organization_id', $org)
                ->get(['e.scope_set_id', 'e.resource_type', 'e.resource_id', 'e.include_descendants', 'e.ownership_mode']) as $e) {
                $entries[$e->scope_set_id][] = [
                    'type' => $e->resource_type, 'id' => (int) $e->resource_id,
                    'desc' => (bool) $e->include_descendants, 'ownership' => $e->ownership_mode,
                ];
            }
        }

        $paths = [];
        foreach ($roleRows as $r) {
            $paths[] = [
                'key' => $r->key, 'effect' => $r->effect,
                'scope' => $entries[$r->scope_set_id] ?? [], // empty scope covers nothing
                'conditions' => $r->conditions ? json_decode($r->conditions, true) : null,
                'source' => 'role_assignment:'.$r->assignment_id,
                'source_label' => 'Role: '.$r->role_name,
                'expires_at' => $r->expires_at,
            ];
        }
        foreach ($directRows as $g) {
            $paths[] = [
                'key' => $g->key, 'effect' => $g->effect,
                // A direct grant without a scope set is organization-wide.
                'scope' => $g->scope_set_id ? ($entries[$g->scope_set_id] ?? []) : [['type' => 'organization', 'id' => $org, 'desc' => true, 'ownership' => 'any']],
                'conditions' => $g->conditions ? json_decode($g->conditions, true) : null,
                'source' => 'direct_grant:'.$g->grant_id,
                'source_label' => 'Direct '.$g->effect,
                'expires_at' => $g->expires_at,
            ];
        }

        return $this->memo[$m->id] = $paths;
    }
}

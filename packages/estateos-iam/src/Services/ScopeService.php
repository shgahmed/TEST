<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Contracts\ScopeResolver;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\ScopeSet;
use EstateOS\IAM\Support\Target;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ScopeService
{
    public function __construct(private readonly ScopeResolver $resolver) {}

    public function resolver(): ScopeResolver
    {
        return $this->resolver;
    }

    /**
     * Validate scope entries against the host hierarchy of the organization.
     * Entry: {type, id, include_descendants?, ownership_mode?}
     *
     * @return list<array{type:string,id:int,include_descendants:bool,ownership_mode:string}>
     */
    public function normalize(int $orgId, array $entries): array
    {
        $allowed = array_merge(['organization'], $this->resolver->resourceTypes());
        $out = [];
        foreach ($entries as $i => $e) {
            $type = (string) ($e['type'] ?? '');
            $id = (int) ($e['id'] ?? 0);
            $mode = (string) ($e['ownership_mode'] ?? 'any');
            if (! in_array($type, $allowed, true) || ! in_array($mode, ['any', 'own', 'assigned'], true)) {
                throw new DomainRuleException("Scope entry #$i is invalid.", 'scope');
            }
            if ($type === 'organization' ? $id !== $orgId : ! $this->resolver->exists($orgId, $type, $id)) {
                // Never accept a node from another tenant (same message as not-found: no enumeration).
                throw new DomainRuleException("Scope entry #$i does not exist in this organization.", 'scope');
            }
            $out["$type:$id"] = [
                'type' => $type, 'id' => $id,
                'include_descendants' => (bool) ($e['include_descendants'] ?? true),
                'ownership_mode' => $mode,
            ];
        }
        if (! $out) {
            throw new DomainRuleException('Select at least one data scope.', 'scope');
        }

        return array_values($out);
    }

    public function createSet(int $orgId, array $entries, ?string $label = null): ScopeSet
    {
        $entries = $this->normalize($orgId, $entries);
        $set = ScopeSet::create(['organization_id' => $orgId, 'label' => $label]);
        foreach ($entries as $e) {
            $set->entries()->create([
                'resource_type' => $e['type'], 'resource_id' => $e['id'],
                'include_descendants' => $e['include_descendants'], 'ownership_mode' => $e['ownership_mode'],
            ]);
        }

        return $set;
    }

    public function replaceEntries(ScopeSet $set, array $entries): array
    {
        $entries = $this->normalize((int) $set->organization_id, $entries);
        $set->entries()->delete();
        foreach ($entries as $e) {
            $set->entries()->create([
                'resource_type' => $e['type'], 'resource_id' => $e['id'],
                'include_descendants' => $e['include_descendants'], 'ownership_mode' => $e['ownership_mode'],
            ]);
        }

        return $entries;
    }

    public function describe(int $orgId, int $setId): array
    {
        return DB::table('iam_scope_entries')->where('scope_set_id', $setId)->get()
            ->map(fn ($e) => [
                'type' => $e->resource_type, 'id' => (int) $e->resource_id,
                'include_descendants' => (bool) $e->include_descendants, 'ownership_mode' => $e->ownership_mode,
                'label' => $e->resource_type === 'organization'
                    ? 'Entire organization'
                    : ($this->resolver->label($orgId, $e->resource_type, (int) $e->resource_id) ?? 'Unknown'),
            ])->all();
    }

    /**
     * Where a membership "sits" for data-scoped administration: the location
     * entries of its active role assignments. Own-only entries (self-service)
     * are ignored. Any organization-level entry makes the target organization-wide.
     */
    public function targetForMembership(Membership $m): Target
    {
        $now = now();
        $entries = DB::table('iam_role_assignments as a')
            ->join('iam_scope_entries as e', 'e.scope_set_id', '=', 'a.scope_set_id')
            ->where('a.membership_id', $m->id)->whereNull('a.revoked_at')
            ->where(fn ($w) => $w->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now))
            ->where('e.ownership_mode', '!=', 'own')
            ->get(['e.resource_type', 'e.resource_id']);

        $orgWide = $entries->isEmpty() || $entries->contains(fn ($e) => $e->resource_type === 'organization');
        $locations = $entries->where('resource_type', '!=', 'organization')
            ->map(fn ($e) => ['type' => $e->resource_type, 'id' => (int) $e->resource_id])->values()->all();

        return new Target((int) $m->organization_id, $locations, (int) $m->user_id, [], $orgWide);
    }

    /** Apply a listScope() result to a query over iam_memberships aliased as $alias. */
    public function applyMembershipFilter(Builder|\Illuminate\Database\Eloquent\Builder $q, array $scope, string $alias = 'iam_memberships'): void
    {
        if ($scope['none'] ?? false) {
            $q->whereRaw('1 = 0');

            return;
        }
        if ($scope['all']) {
            return;
        }
        $nodes = array_keys($scope['nodes']);
        $now = now();
        $q->whereExists(function ($s) use ($alias, $nodes, $now) {
            $s->from('iam_role_assignments as fa')->join('iam_scope_entries as fe', 'fe.scope_set_id', '=', 'fa.scope_set_id')
                ->whereColumn('fa.membership_id', "$alias.id")->whereNull('fa.revoked_at')
                ->where(fn ($w) => $w->whereNull('fa.expires_at')->orWhere('fa.expires_at', '>', $now))
                ->where('fe.ownership_mode', '!=', 'own')
                ->whereIn(DB::raw("CONCAT(fe.resource_type, ':', fe.resource_id)"), $nodes ?: ['-']);
        })->whereNotExists(function ($s) use ($alias, $now) {
            $s->from('iam_role_assignments as ga')->join('iam_scope_entries as ge', 'ge.scope_set_id', '=', 'ga.scope_set_id')
                ->whereColumn('ga.membership_id', "$alias.id")->whereNull('ga.revoked_at')
                ->where(fn ($w) => $w->whereNull('ga.expires_at')->orWhere('ga.expires_at', '>', $now))
                ->where('ge.ownership_mode', '!=', 'own')
                ->where('ge.resource_type', 'organization');
        });
    }
}

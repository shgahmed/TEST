<?php

namespace EstateOS\IAM\Contracts;

/**
 * Host-owned organization hierarchy (company/branch/property/building/floor/unit...).
 * The IAM core never queries host property tables directly; it asks this contract.
 * Every method MUST only return nodes that belong to $organizationId.
 */
interface ScopeResolver
{
    /** Ordered resource types below "organization", e.g. ['company','property','building']. */
    public function resourceTypes(): array;

    public function exists(int $organizationId, string $type, int $id): bool;

    /** Ancestors of a node from nearest to root, as [['type'=>..,'id'=>..], ...] (organization excluded). */
    public function ancestors(int $organizationId, string $type, int $id): array;

    /** Direct children of a node (or roots when $type is null): [['type','id','name','has_children'], ...]. */
    public function children(int $organizationId, ?string $type, ?int $id): array;

    /** All descendants of a node, including itself: [['type','id'], ...]. */
    public function descendants(int $organizationId, string $type, int $id): array;

    public function label(int $organizationId, string $type, int $id): ?string;
}

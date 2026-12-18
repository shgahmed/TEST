<?php

namespace EstateOS\IAM\Support;

use EstateOS\IAM\Contracts\ScopeResolver;

/** Default resolver for hosts without a hierarchy: organization-wide scopes only. */
class NullScopeResolver implements ScopeResolver
{
    public function resourceTypes(): array
    {
        return [];
    }

    public function exists(int $organizationId, string $type, int $id): bool
    {
        return false;
    }

    public function ancestors(int $organizationId, string $type, int $id): array
    {
        return [];
    }

    public function children(int $organizationId, ?string $type, ?int $id): array
    {
        return [];
    }

    public function descendants(int $organizationId, string $type, int $id): array
    {
        return [];
    }

    public function label(int $organizationId, string $type, int $id): ?string
    {
        return null;
    }
}

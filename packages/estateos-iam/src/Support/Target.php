<?php

namespace EstateOS\IAM\Support;

/**
 * A protected target for an authorization decision: which organization it belongs
 * to, where it sits in the host hierarchy, who owns it, and typed attributes used
 * by conditions (amount in minor units, currency, status, period...).
 */
final class Target
{
    /** @param list<array{type:string,id:int}> $locations */
    public function __construct(
        public readonly int $organizationId,
        public readonly array $locations = [],
        public readonly ?int $ownerUserId = null,
        public readonly array $attributes = [],
        public readonly bool $organizationWide = false,
    ) {}

    public static function organization(int $orgId, array $attributes = []): self
    {
        return new self($orgId, [], null, $attributes, true);
    }
}

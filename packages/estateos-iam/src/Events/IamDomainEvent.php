<?php

namespace EstateOS\IAM\Events;

/** Generic relay of outbox events: UserInvited, MembershipStatusChanged, RoleGrantsChanged, ScopeChanged, SessionRevoked, SecurityAlertRaised. */
class IamDomainEvent
{
    public function __construct(
        public readonly string $name,
        public readonly ?int $organizationId,
        public readonly array $payload,
        public readonly string $idempotencyKey,
    ) {}
}

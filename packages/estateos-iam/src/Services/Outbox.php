<?php

namespace EstateOS\IAM\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transactional outbox for domain events (UserInvited, MembershipStatusChanged,
 * RoleGrantsChanged, ScopeChanged, SessionRevoked, SecurityAlertRaised).
 * Call inside the same DB transaction as the mutation. Consumers are deduplicated
 * by idempotency_key; `php artisan iam:outbox-dispatch` relays them to Laravel events.
 */
class Outbox
{
    public const EVENTS = ['UserInvited', 'MembershipStatusChanged', 'RoleGrantsChanged', 'ScopeChanged',
        'SessionRevoked', 'ApprovalDecided', 'SecurityAlertRaised'];

    public function push(string $event, ?int $orgId, array $payload, ?string $idempotencyKey = null): void
    {
        DB::table('iam_outbox')->insertOrIgnore([
            'organization_id' => $orgId,
            'event' => $event,
            'payload' => json_encode(AuditLogger::redact($payload)),
            'idempotency_key' => $idempotencyKey ?? $event.':'.Str::uuid(),
            'created_at' => now(),
        ]);
    }
}

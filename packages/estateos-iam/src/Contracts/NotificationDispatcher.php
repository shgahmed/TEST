<?php

namespace EstateOS\IAM\Contracts;

interface NotificationDispatcher
{
    /** Deliver an IAM notification. Mandatory security notices ignore user opt-outs. */
    public function notify(int $userId, ?int $organizationId, string $type, string $title, ?string $body = null, bool $mandatory = false): void;
}

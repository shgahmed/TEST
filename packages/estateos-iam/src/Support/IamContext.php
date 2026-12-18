<?php

namespace EstateOS\IAM\Support;

use EstateOS\IAM\Models\Membership;
use Illuminate\Contracts\Auth\Authenticatable;
use RuntimeException;

/**
 * The single validated organization context of the current request or job.
 * Populated by the iam.context middleware from server-side session state
 * (never from a client-supplied organization id), or explicitly by queued jobs.
 */
class IamContext
{
    private ?Authenticatable $user = null;

    private ?Membership $membership = null;

    public function set(Authenticatable $user, Membership $membership): void
    {
        if ((int) $membership->user_id !== (int) $user->getAuthIdentifier()) {
            throw new RuntimeException('Membership does not belong to the user.');
        }
        $this->user = $user;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->user = null;
        $this->membership = null;
    }

    public function has(): bool
    {
        return $this->membership !== null;
    }

    public function user(): Authenticatable
    {
        return $this->user ?? throw new RuntimeException('No IAM context.');
    }

    public function userId(): int
    {
        return (int) $this->user()->getAuthIdentifier();
    }

    public function membership(): Membership
    {
        return $this->membership ?? throw new RuntimeException('No IAM context.');
    }

    public function organizationId(): int
    {
        return (int) $this->membership()->organization_id;
    }
}

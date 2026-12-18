<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Services\UserLifecycleService;
use Illuminate\Console\Command;

class ExpireMemberships extends Command
{
    protected $signature = 'iam:expire-memberships';

    protected $description = 'Mark memberships past their expiry date as expired and revoke their sessions (idempotent)';

    public function handle(UserLifecycleService $users): int
    {
        $this->info('Expired memberships: '.$users->expireDue());

        return self::SUCCESS;
    }
}

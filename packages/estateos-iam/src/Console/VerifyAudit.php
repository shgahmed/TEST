<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Services\AuditLogger;
use Illuminate\Console\Command;

class VerifyAudit extends Command
{
    protected $signature = 'iam:audit-verify';

    protected $description = 'Verify the audit log hash chain (tamper evidence)';

    public function handle(): int
    {
        $r = AuditLogger::verifyChain();
        if ($r['ok']) {
            $this->info("Audit chain intact ({$r['checked']} records).");

            return self::SUCCESS;
        }
        $this->error("Audit chain BROKEN at record #{$r['broken_at']} after {$r['checked']} valid records.");

        return self::FAILURE;
    }
}

<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Services\CatalogService;
use Illuminate\Console\Command;

class SyncCatalog extends Command
{
    protected $signature = 'iam:sync-catalog';

    protected $description = 'Register permission keys from trusted manifests (idempotent; removed keys are deprecated, never deleted)';

    public function handle(CatalogService $catalog): int
    {
        $r = $catalog->sync();
        $this->info("Permission catalog synced: {$r['created']} created, {$r['updated']} updated, {$r['deprecated']} deprecated.");

        return self::SUCCESS;
    }
}

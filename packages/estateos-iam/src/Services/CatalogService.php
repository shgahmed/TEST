<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Support\Manifest;
use Illuminate\Support\Facades\DB;

/** Synchronizes the permission catalog table from trusted manifests (idempotent). */
class CatalogService
{
    public function __construct(private readonly Manifest $manifest) {}

    /** @return array{created:int,updated:int,deprecated:int} */
    public function sync(): array
    {
        $now = now();
        $keys = [];
        $created = $updated = 0;
        foreach ($this->manifest->permissions() as $p) {
            $keys[] = $p['key'];
            $row = [
                'module' => $p['module'], 'page' => $p['page'], 'action' => $p['action'], 'label' => $p['label'],
                'priority' => $p['priority'], 'is_sensitive' => $p['sensitive'], 'source' => $p['source'],
                'deprecated_at' => null, 'updated_at' => $now,
            ];
            if (DB::table('iam_permissions')->where('key', $p['key'])->exists()) {
                $updated += DB::table('iam_permissions')->where('key', $p['key'])->update($row) ? 1 : 0;
            } else {
                DB::table('iam_permissions')->insert($row + ['key' => $p['key'], 'created_at' => $now]);
                $created++;
            }
        }
        // Keys removed from manifests are deprecated, never deleted (history keeps references).
        $deprecated = DB::table('iam_permissions')->whereNotIn('key', $keys)->whereNull('deprecated_at')->update(['deprecated_at' => $now]);

        return compact('created', 'updated', 'deprecated');
    }
}

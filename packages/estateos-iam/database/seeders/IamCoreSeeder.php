<?php

namespace EstateOS\IAM\Database\Seeders;

use EstateOS\IAM\Services\CatalogService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Production-safe, idempotent: permission catalog + protected platform role templates.
 * Creates NO users and NO credentials. Bootstrap the first admin with
 * `php artisan iam:bootstrap-admin you@example.com`.
 */
class IamCoreSeeder extends Seeder
{
    public function run(): void
    {
        app(CatalogService::class)->sync();
        $perms = DB::table('iam_permissions')->whereNull('deprecated_at')->pluck('id', 'key');

        $templates = [
            'super_admin' => [
                'name' => 'Super Admin', 'description' => 'Protected platform role. Full IAM authority inside the selected organization context; audited; cannot bypass MFA or tenant isolation.',
                'keys' => array_keys($perms->all()),
            ],
            'org_admin' => [
                'name' => 'Organization Admin', 'description' => 'Administers users, roles and data access within the organization. Cannot change retention or SSO.',
                'keys' => array_values(array_filter(array_keys($perms->all()), fn ($k) => ! in_array($k, [
                    'iam.settings.retention.configure', 'iam.sso.configure', 'iam.settings.auth.configure',
                ], true))),
            ],
            'auditor' => [
                'name' => 'Read-only Auditor', 'description' => 'Views IAM configuration, history and reports. No create, modify, approve or delete rights.',
                'keys' => array_values(array_filter(array_keys($perms->all()), fn ($k) => str_starts_with($k, 'iam.') && str_ends_with($k, '.view')
                    && ! str_starts_with($k, 'iam.profile.'))),
            ],
            'self_service' => [
                'name' => 'Self Service', 'description' => 'Baseline own-identity access (profile, password, MFA, sessions, preferences). Assigned automatically with own-only scope.',
                'keys' => array_values(array_filter(array_keys($perms->all()), fn ($k) => str_starts_with($k, 'iam.profile.'))),
            ],
        ];

        foreach ($templates as $code => $t) {
            $existing = DB::table('iam_roles')->whereNull('organization_id')->where('code', $code)->first();
            $roleId = $existing?->id ?? DB::table('iam_roles')->insertGetId([
                'organization_id' => null, 'code' => $code, 'name' => $t['name'], 'description' => $t['description'],
                'status' => 'active', 'is_protected' => true, 'is_system' => true, 'version' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($existing) {
                DB::table('iam_roles')->where('id', $roleId)->update(['name' => $t['name'], 'description' => $t['description'], 'is_protected' => true, 'is_system' => true]);
            }
            foreach ($t['keys'] as $key) {
                DB::table('iam_role_permissions')->insertOrIgnore([
                    'role_id' => $roleId, 'permission_id' => $perms[$key], 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}

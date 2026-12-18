<?php

namespace Database\Seeders;

use EstateOS\IAM\Database\Seeders\IamCoreSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Production-safe: permission catalog + protected role templates (no users, no credentials).
        $this->call(IamCoreSeeder::class);

        // Synthetic demo data only in local/testing.
        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoSeeder::class);
        }
    }
}

<?php

namespace Tests;

use EstateOS\IAM\Database\Seeders\IamCoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\IamFixtures;

abstract class TestCase extends BaseTestCase
{
    use IamFixtures;
    use RefreshDatabase;

    /** Seed the permission catalog and protected role templates once per run (MySQL: iam_claude_test). */
    protected string $seeder = IamCoreSeeder::class;

    protected bool $seed = true;

    /**
     * Each HTTP call in a test is a new request: drop request-scoped singletons
     * (IamContext, AuthorizationService caches) like a real server would.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}

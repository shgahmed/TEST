<?php

namespace Tests\Feature;

use EstateOS\IAM\Http\Controllers\DeferredController;
use EstateOS\IAM\Support\Manifest;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** PKG-01 / APP-01 (deferred) / UI-01 (navigation & every action wired or explicitly deferred) */
class PackageIntegrationTest extends TestCase
{
    public function test_every_sitemap_page_has_a_named_route(): void
    {
        $missing = [];
        foreach (app(Manifest::class)->pages() as $id => $page) {
            if (! Route::has($page['route_name'])) {
                $missing[] = "$id ({$page['route_name']})";
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_every_action_is_wired_or_its_page_is_explicitly_deferred(): void
    {
        $unwired = [];
        foreach (app(Manifest::class)->pages() as $id => $page) {
            foreach ($page['actions'] as $action) {
                $name = 'iam.cmd.'.$id.'.'.$action['id'];
                $deferredPage = isset(DeferredController::REASONS[$id]);
                $exportOrImport = in_array($action['id'], ['import'], true);
                if ($deferredPage || $exportOrImport) {
                    $this->assertFalse(Route::has($name), "$name must not be registered for a deferred feature");

                    continue;
                }
                if (! Route::has($name) && ! Route::has('iam.cmd.'.$id) && $action['id'] !== 'compare') {
                    $unwired[] = $name;
                }
            }
        }
        $this->assertSame([], $unwired);
    }

    public function test_deferred_features_have_no_working_commands(): void
    {
        $org = $this->org();
        $sa = $this->orgAdmin($org, 'super_admin');

        $this->confirmed($sa)->post('/iam/commands/approvals/approve/1')->assertNotFound();
        $this->post('/iam/commands/groups/create')->assertNotFound();
        $this->inertia()->get('/iam/approvals')->assertOk()->assertJsonPath('component', 'IAM/Deferred');
    }

    public function test_package_uses_the_host_user_model_and_resolver(): void
    {
        $this->assertSame(\App\Models\User::class, config('iam.user_model'));
        $this->assertInstanceOf(\App\Iam\LocationScopeResolver::class, app(\EstateOS\IAM\Contracts\ScopeResolver::class));
        $this->assertNotEmpty(app(Manifest::class)->permissions());
    }

    public function test_catalog_sync_is_idempotent(): void
    {
        $before = \DB::table('iam_permissions')->count();
        $this->artisan('iam:sync-catalog')->assertSuccessful();
        $this->artisan('iam:sync-catalog')->assertSuccessful();
        $this->assertSame($before, \DB::table('iam_permissions')->count());
    }

    public function test_bootstrap_admin_command_creates_an_invited_super_admin(): void
    {
        $org = $this->org();
        $this->artisan('iam:bootstrap-admin', ['email' => 'root@example.test', '--org-code' => $org->code, '--name' => 'Root Admin'])->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'root@example.test']);
    }
}

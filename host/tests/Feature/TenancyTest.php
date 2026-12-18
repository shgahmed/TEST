<?php

namespace Tests\Feature;

use EstateOS\IAM\Models\Export;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** TEN-01: organization isolation by URL, payload, search, export, counts and context switch. */
class TenancyTest extends TestCase
{
    private function twoTenants(): array
    {
        $a = $this->org('alpha', 'Alpha Estates');
        $b = $this->org('beta', 'Beta Realty');
        $adminA = $this->orgAdmin($a);
        $victim = $this->member($b, 'general', [], ['name' => 'Beta Secret Person', 'email' => 'secret@beta.test']);

        return [$a, $b, $adminA, $victim];
    }

    public function test_forged_url_to_another_tenant_user_is_not_found(): void
    {
        [, , $adminA, $victim] = $this->twoTenants();

        $this->as($adminA)->get("/iam/users/{$victim->id}")->assertNotFound();
        $this->get("/iam/users/{$victim->id}/edit")->assertNotFound();
    }

    public function test_forged_command_against_another_tenant_is_rejected_and_nothing_changes(): void
    {
        [, , $adminA, $victim] = $this->twoTenants();

        $this->confirmed($adminA)->patch("/iam/commands/users/edit/edit/{$victim->id}", [
            'name' => 'Hijacked', 'user_type' => 'general', 'starts_at' => now()->toDateString(), 'version' => $victim->version,
        ])->assertNotFound();
        $this->post("/iam/commands/users/detail/lock/{$victim->id}", ['reason' => 'cross tenant attempt'])->assertNotFound();
        $this->post("/iam/commands/users/bulk-status", ['ids' => [$victim->id], 'action' => 'deactivate', 'reason' => 'cross tenant', 'idempotency_key' => fake()->uuid()]);

        $this->assertSame('Beta Secret Person', $victim->user->fresh()->name);
        $this->assertSame('active', $victim->fresh()->status);
        $this->assertNull($victim->fresh()->locked_at);
    }

    public function test_search_list_and_counts_never_include_another_tenant(): void
    {
        [, , $adminA] = $this->twoTenants();

        $page = $this->as($adminA)->inertia()->get('/iam/users?q=Secret')->json('props');
        $this->assertSame(0, $page['users']['meta']['total']);

        $metrics = $this->inertia()->get('/iam/dashboard')->json('props.metrics');
        $this->assertSame(1, $metrics['kpis']['total'], 'only the Alpha admin exists in Alpha');
    }

    public function test_export_contains_only_the_current_tenant(): void
    {
        Storage::fake('local');
        [, , $adminA] = $this->twoTenants();

        $this->confirmed($adminA)->post('/iam/commands/users/export', [])->assertSessionHasNoErrors();

        $export = Export::latest('created_at')->firstOrFail();
        $this->assertSame('ready', $export->fresh()->status);
        $csv = Storage::disk('local')->get($export->fresh()->path);
        $this->assertStringNotContainsString('secret@beta.test', $csv);
        $this->assertStringContainsString($adminA->user->email, $csv);
    }

    public function test_csv_columns_stay_aligned_when_optional_values_are_empty(): void
    {
        Storage::fake('local');
        [$a, , $adminA] = $this->twoTenants();
        $this->member($a, 'general', [], ['name' => 'No Username Person']);

        $this->confirmed($adminA)->post('/iam/commands/users/export', []);
        $lines = array_map('str_getcsv', array_filter(explode("\n", Storage::disk('local')->get(Export::latest('created_at')->first()->fresh()->path))));
        $width = count(array_shift($lines));
        foreach ($lines as $line) {
            $this->assertCount($width, $line);
        }
    }

    public function test_context_switch_to_an_organization_without_membership_is_refused(): void
    {
        [, $b, $adminA] = $this->twoTenants();

        $this->as($adminA)->post('/iam/context', ['organization_id' => $b->id])->assertNotFound();
        $this->get('/iam/users/'.$adminA->id)->assertOk();
    }

    public function test_context_switch_with_a_valid_second_membership_rotates_session_and_scopes_data(): void
    {
        [$a, $b, $adminA] = $this->twoTenants();
        $this->member($b, 'admin', [[$this->systemRole('org_admin'), [['organization', $b->id]]]], [], $adminA->user);

        $this->as($adminA)->get('/iam/dashboard');
        $before = session()->getId();
        $this->post('/iam/context', ['organization_id' => $b->id])->assertRedirect();
        $this->assertNotSame($before, session()->getId());
        $this->assertSame($b->id, session('iam.organization_id'));
    }

    public function test_scope_children_endpoint_does_not_leak_other_tenant_nodes(): void
    {
        [$a, $b, $adminA] = $this->twoTenants();
        $foreign = $this->location($b, 'company', 'Beta Company');

        $this->as($adminA)->getJson("/iam/scope/children?type=company&id={$foreign}")->assertNotFound();
        $this->getJson('/iam/scope/children')->assertOk()->assertJsonMissing(['name' => 'Beta Company']);
    }
}

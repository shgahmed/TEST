<?php

namespace Tests\Feature;

use EstateOS\IAM\Authorization\ConditionEvaluator;
use EstateOS\IAM\Models\Export;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** FIELD-01 */
class FieldPermissionTest extends TestCase
{
    private function setup3(string $phoneMode, string $remarksMode = 'editable'): array
    {
        $org = $this->org();
        $role = $this->role($org, 'operator', ['iam.users.view', 'iam.users.edit', 'iam.users.export']);
        foreach (['iam.user.phone' => $phoneMode, 'iam.user.remarks' => $remarksMode] as $field => $mode) {
            DB::table('iam_field_permissions')->insert(['organization_id' => $org->id, 'role_id' => $role->id, 'field_key' => $field, 'mode' => $mode, 'created_at' => now(), 'updated_at' => now()]);
        }
        $viewer = $this->member($org, 'general', [[$role, [['organization', $org->id]]]]);
        $target = $this->member($org, 'general', [], ['phone' => '+8801712345678', 'remarks' => 'confidential remark']);

        return [$org, $viewer, $target];
    }

    public function test_hidden_field_is_absent_from_list_detail_and_export(): void
    {
        Storage::fake('local');
        [, $viewer, $target] = $this->setup3('hidden', 'hidden');

        $row = collect($this->as($viewer)->inertia()->get('/iam/users')->json('props.users.data'))->firstWhere('id', $target->id);
        $this->assertArrayNotHasKey('phone', $row);
        $detail = $this->inertia()->get("/iam/users/{$target->id}")->assertOk();
        $this->assertStringNotContainsString('+8801712345678', $detail->getContent());
        $this->assertStringNotContainsString('confidential remark', $detail->getContent());

        $this->confirmed($viewer)->post('/iam/commands/users/export', []);
        $csv = Storage::disk('local')->get(Export::latest('created_at')->first()->fresh()->path);
        $this->assertStringNotContainsString('+8801712345678', $csv);
    }

    public function test_masked_field_never_leaks_the_raw_value(): void
    {
        [, $viewer, $target] = $this->setup3('masked');

        $res = $this->as($viewer)->inertia()->get('/iam/users');
        $row = collect($res->json('props.users.data'))->firstWhere('id', $target->id);
        $this->assertStringEndsWith('678', $row['phone']);
        $this->assertStringNotContainsString('+8801712345678', $res->getContent());
    }

    public function test_forbidden_write_is_rejected_and_nothing_changes(): void
    {
        [, $viewer, $target] = $this->setup3('read_only', 'read_only');

        $this->confirmed($viewer)->from("/iam/users/{$target->id}/edit")->patch("/iam/commands/users/edit/edit/{$target->id}", [
            'name' => $target->user->name, 'user_type' => 'general', 'starts_at' => now()->subDay()->toDateString(),
            'phone' => '+8801999999999', 'version' => $target->version,
        ])->assertSessionHasErrors('phone');

        $this->assertSame('+8801712345678', DB::table('iam_user_profiles')->where('user_id', $target->user_id)->value('phone'));
    }

    public function test_most_restrictive_rule_wins_across_roles(): void
    {
        [$org, $viewer, $target] = $this->setup3('editable');
        $second = $this->role($org, 'second', ['iam.users.view']);
        DB::table('iam_field_permissions')->insert(['organization_id' => $org->id, 'role_id' => $second->id, 'field_key' => 'iam.user.phone', 'mode' => 'hidden', 'created_at' => now(), 'updated_at' => now()]);
        $this->assignRole($viewer, $second, [['organization', $org->id]]);

        $row = collect($this->as($viewer)->inertia()->get('/iam/users')->json('props.users.data'))->firstWhere('id', $target->id);
        $this->assertArrayNotHasKey('phone', $row);
    }

    public function test_condition_boundaries(): void
    {
        $c = new ConditionEvaluator;
        $limit = ['schema' => 1, 'all' => [['type' => 'amount_lte', 'minor' => 500000, 'currency' => 'BDT']]];
        $this->assertTrue($c->evaluate($limit, ['amount_minor' => 500000, 'currency' => 'BDT'], 1, null));
        $this->assertFalse($c->evaluate($limit, ['amount_minor' => 500001, 'currency' => 'BDT'], 1, null));
        $this->assertFalse($c->evaluate($limit, ['amount_minor' => 1, 'currency' => 'USD'], 1, null), 'currency mismatch never authorizes');
        $this->assertNull($c->evaluate($limit, [], 1, null), 'missing attribute is unknown');

        $status = ['schema' => 1, 'all' => [['type' => 'status_in', 'values' => ['draft']]]];
        $this->assertTrue($c->evaluate($status, ['status' => 'draft'], 1, null));
        $this->assertFalse($c->evaluate($status, ['status' => 'posted'], 1, null));

        $hours = ['schema' => 1, 'all' => [['type' => 'business_hours', 'start' => '09:00', 'end' => '17:00', 'timezone' => 'Asia/Dhaka']]];
        $this->assertTrue($c->evaluate($hours, [], 1, null, CarbonImmutable::parse('2026-12-17 03:00', 'UTC'))); // 09:00 Dhaka
        $this->assertFalse($c->evaluate($hours, [], 1, null, CarbonImmutable::parse('2026-12-17 11:00', 'UTC'))); // 17:00 Dhaka (end exclusive)
        $this->assertNull($c->evaluate(['schema' => 2, 'all' => []], [], 1, null), 'unknown schema is unknown');
    }
}

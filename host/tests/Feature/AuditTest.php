<?php

namespace Tests\Feature;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** AUD-01 */
class AuditTest extends TestCase
{
    public function test_successful_and_denied_sensitive_actions_are_audited(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $staff = $this->member($org, 'general');
        $other = $this->member($org, 'general');

        $this->confirmed($admin)->post("/iam/commands/users/detail/lock/{$staff->id}", ['reason' => 'audit check']);
        $this->assertDatabaseHas('iam_audit_logs', ['actor_id' => $admin->user_id, 'subject_id' => $staff->id, 'outcome' => 'success', 'reason' => 'audit check']);

        $this->as($other)->post("/iam/commands/users/detail/unlock/{$staff->id}", ['reason' => 'not mine to do']);
        $this->assertDatabaseHas('iam_audit_logs', ['actor_id' => $other->user_id, 'outcome' => 'denied']);
    }

    public function test_secrets_are_never_written_to_the_audit_log(): void
    {
        $org = $this->org();
        $staff = $this->member($org, 'general');
        $new = 'brand-new-secret-passphrase-99';

        $this->as($staff)->withSession(['auth.password_confirmed_at' => time()])
            ->post('/iam/commands/profile/password/change', ['current_password' => $this->password, 'password' => $new, 'password_confirmation' => $new])
            ->assertSessionHasNoErrors();

        $dump = DB::table('iam_audit_logs')->get()->toJson();
        $this->assertStringNotContainsString($new, $dump);
        $this->assertStringNotContainsString($this->password, $dump);
        $this->assertSame(['password' => '[REDACTED]', 'name' => 'x'], AuditLogger::redact(['password' => 'p', 'name' => 'x']));
    }

    public function test_audit_rows_cannot_be_updated_even_by_sql(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $this->confirmed($admin)->post('/iam/commands/users/export', []);

        $this->expectException(QueryException::class);
        DB::table('iam_audit_logs')->update(['reason' => 'tampered']);
    }

    public function test_hash_chain_detects_deleted_rows(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $staff = $this->member($org, 'general');
        $this->confirmed($admin);
        foreach (['first', 'second', 'third'] as $r) {
            $this->post("/iam/commands/users/detail/revoke-sessions/{$staff->id}", ['reason' => "reason $r"]);
        }
        $this->artisan('iam:audit-verify')->assertSuccessful();

        $middle = DB::table('iam_audit_logs')->orderBy('id')->skip(1)->value('id');
        DB::table('iam_audit_logs')->where('id', $middle)->delete();
        $this->artisan('iam:audit-verify')->assertFailed();
    }

    public function test_retention_pruning_keeps_the_chain_verifiable(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        app(\EstateOS\IAM\Support\IamContext::class)->set($admin->user, $admin);
        $audit = app(AuditLogger::class);
        $this->travelTo(now()->subDays(3000));
        $audit->record(['module' => 'IAM', 'page' => 'Test', 'action' => 'test', 'event' => 'test.old', 'reason' => 'very old']);
        $this->travelBack();
        $audit->record(['module' => 'IAM', 'page' => 'Test', 'action' => 'test', 'event' => 'test.new', 'reason' => 'recent']);
        app(\EstateOS\IAM\Support\IamContext::class)->clear();

        $this->artisan('iam:prune')->assertSuccessful();
        $this->assertDatabaseMissing('iam_audit_logs', ['reason' => 'very old']);
        $this->assertDatabaseHas('iam_audit_logs', ['reason' => 'recent']);
        $this->artisan('iam:audit-verify')->assertSuccessful();
    }

    public function test_business_change_rolls_back_when_audit_write_fails(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'viewer', ['iam.users.view']);
        $this->app->instance(AuditLogger::class, new class extends AuditLogger
        {
            public function __construct() {}

            public function record(array $entry): void
            {
                throw new \RuntimeException('audit store unavailable');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->confirmed($admin)->post('/iam/commands/users/create/create', [
                'name' => 'Should Not Exist', 'email' => 'ghost@example.test', 'user_type' => 'general', 'starts_at' => now()->toDateString(),
                'roles' => [['role_id' => $role->id, 'scope' => [['type' => 'organization', 'id' => $org->id]]]],
            ]);
            $this->fail('expected the audit failure to abort the command');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit store unavailable', $e->getMessage());
        }
        $this->assertDatabaseMissing('users', ['email' => 'ghost@example.test']);
        $this->assertSame(1, Membership::where('organization_id', $org->id)->count());
    }
}

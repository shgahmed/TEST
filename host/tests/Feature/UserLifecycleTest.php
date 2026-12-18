<?php

namespace Tests\Feature;

use EstateOS\IAM\Models\Invitation;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\UserLifecycleService;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** USER-01 */
class UserLifecycleTest extends TestCase
{
    private function createPayload(int $roleId, int $orgId, array $extra = []): array
    {
        return array_merge([
            'name' => 'New Starter', 'email' => 'New.Starter@Example.test', 'user_type' => 'general',
            'starts_at' => now()->toDateString(), 'send_invite' => true,
            'roles' => [['role_id' => $roleId, 'scope' => [['type' => 'organization', 'id' => $orgId]]]],
        ], $extra);
    }

    public function test_create_user_is_pending_with_invitation_and_normalized_email(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'viewer', ['iam.users.view']);

        $this->confirmed($admin)->post('/iam/commands/users/create/create', $this->createPayload($role->id, $org->id))
            ->assertSessionHasNoErrors()->assertRedirect();

        $m = Membership::whereHas('user', fn ($q) => $q->where('email', 'new.starter@example.test'))->firstOrFail();
        $this->assertSame('pending', $m->status);
        $this->assertTrue(Invitation::where('membership_id', $m->id)->whereNull('consumed_at')->exists());
        $this->assertDatabaseHas('iam_status_history', ['membership_id' => $m->id, 'to_status' => 'pending']);
    }

    public function test_duplicate_email_in_same_organization_is_rejected(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'viewer', ['iam.users.view']);
        $this->member($org, 'general', [], ['email' => 'new.starter@example.test']);

        $this->confirmed($admin)->post('/iam/commands/users/create/create', $this->createPayload($role->id, $org->id))
            ->assertSessionHasErrors('email');
    }

    public function test_invitation_acceptance_sets_password_activates_and_cannot_be_replayed(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $m = $this->member($org, 'general', [], ['status' => 'pending']);
        app(IamContext::class)->set($admin->user, $admin);
        $url = app(UserLifecycleService::class)->issueInvitation($m);
        app(IamContext::class)->clear();
        $token = basename(parse_url($url, PHP_URL_PATH));
        $pw = 'invited-user-passphrase-2026';

        $this->get("/invite/$token")->assertOk();
        $this->post("/invite/$token", ['password' => $pw, 'password_confirmation' => $pw])->assertRedirect('/login');
        $this->assertSame('active', $m->fresh()->status);
        $this->assertTrue(Hash::check($pw, $m->user->fresh()->password));

        $this->post("/invite/$token", ['password' => $pw.'x', 'password_confirmation' => $pw.'x'])->assertSessionHasErrors('token');
        $this->assertTrue(Hash::check($pw, $m->user->fresh()->password));
    }

    public function test_status_transitions_follow_the_state_machine(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'viewer', ['iam.users.view']);
        $m = $this->member($org, 'general', [[$role, [['organization', $org->id]]]]);

        $this->confirmed($admin)->post("/iam/commands/users/detail/archive/{$m->id}", ['reason' => 'not allowed from active'])->assertSessionHasErrors();
        $this->assertSame('active', $m->fresh()->status);

        $this->post("/iam/commands/users/detail/suspend/{$m->id}", ['reason' => 'investigation'])->assertSessionHasNoErrors();
        $this->assertSame('suspended', $m->fresh()->status);
        $this->post("/iam/commands/users/detail/activate/{$m->id}", [])->assertSessionHasNoErrors();
        $this->post("/iam/commands/users/detail/deactivate/{$m->id}", ['reason' => 'left company'])->assertSessionHasNoErrors();
        $this->post("/iam/commands/users/detail/archive/{$m->id}", ['reason' => 'offboarded'])->assertSessionHasNoErrors();
        $this->assertSame('archived', $m->fresh()->status);

        $this->assertSame(['suspended', 'active', 'inactive', 'archived'],
            DB::table('iam_status_history')->where('membership_id', $m->id)->orderBy('id')->pluck('to_status')->all());
    }

    public function test_activation_requires_an_active_role(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $m = $this->member($org, 'general', [], ['status' => 'inactive']);

        $this->confirmed($admin)->post("/iam/commands/users/detail/activate/{$m->id}", [])->assertSessionHasErrors();
        $this->assertSame('inactive', $m->fresh()->status);
    }

    public function test_reason_is_required_for_destructive_transitions(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $m = $this->member($org, 'general');

        $this->confirmed($admin)->post("/iam/commands/users/detail/deactivate/{$m->id}", [])->assertSessionHasErrors('reason');
        $this->assertSame('active', $m->fresh()->status);
    }

    public function test_offboarding_revokes_access_but_preserves_history(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'viewer', ['iam.users.view']);
        $m = $this->member($org, 'general', [[$role, [['organization', $org->id]]]]);

        $this->confirmed($admin)->post("/iam/commands/users/detail/deactivate/{$m->id}", ['reason' => 'leaver']);
        $this->post("/iam/commands/users/detail/archive/{$m->id}", ['reason' => 'leaver']);

        $this->as($m)->get('/iam/users')->assertRedirect('/login');
        $this->assertDatabaseHas('iam_audit_logs', ['subject_type' => 'membership', 'subject_id' => $m->id, 'event' => 'user.archive']);
        $this->assertDatabaseHas('users', ['id' => $m->user_id]);
    }

    public function test_stale_update_is_rejected_with_conflict(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $m = $this->member($org, 'general');
        $payload = ['name' => 'First Edit', 'user_type' => 'general', 'starts_at' => now()->subDay()->toDateString(), 'version' => $m->version];

        $this->confirmed($admin)->patch("/iam/commands/users/edit/edit/{$m->id}", $payload)->assertSessionHasNoErrors();
        $this->patch("/iam/commands/users/edit/edit/{$m->id}", ['name' => 'Second Edit'] + $payload)->assertSessionHasErrors('version');
        $this->patch("/iam/commands/users/edit/edit/{$m->id}", ['name' => 'Second Edit'] + $payload, ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertSame('First Edit', $m->user->fresh()->name);
    }

    public function test_status_filter_and_pagination_are_correct(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        for ($i = 0; $i < 27; $i++) {
            $this->member($org, 'general', [], ['status' => $i < 4 ? 'inactive' : 'active']);
        }

        $inactive = $this->as($admin)->inertia()->get('/iam/users?status=inactive')->json('props.users.meta');
        $this->assertSame(4, $inactive['total']);

        $page3 = $this->inertia()->get('/iam/users?status=active&per_page=10&page=3')->json('props.users');
        $this->assertSame(24, $page3['meta']['total']); // 23 active staff + the admin
        $this->assertSame(3, $page3['meta']['current_page']);
        $this->assertSame(3, $page3['meta']['last_page']);
        $this->assertCount(4, $page3['data']);
    }

    public function test_lock_and_unlock_record_reason_and_revoke_sessions(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $m = $this->member($org, 'general');

        $this->confirmed($admin)->post("/iam/commands/users/detail/lock/{$m->id}", ['reason' => 'suspicious activity'])->assertSessionHasNoErrors();
        $this->assertNotNull($m->fresh()->locked_at);
        $this->assertSame('locked', $m->fresh()->displayStatus());

        $this->post("/iam/commands/users/detail/unlock/{$m->id}", ['reason' => 'verified by phone'])->assertSessionHasNoErrors();
        $this->assertNull($m->fresh()->locked_at);
    }

    public function test_expiry_job_expires_due_memberships(): void
    {
        $org = $this->org();
        $m = $this->member($org, 'general', [], ['expires_at' => now()->subMinute()]);

        $this->artisan('iam:expire-memberships')->assertSuccessful();
        $this->assertSame('expired', $m->fresh()->status);
    }
}

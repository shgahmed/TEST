<?php

namespace Tests\Feature;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\RoleAssignment;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** RBAC-01 / RBAC-02 */
class RbacTest extends TestCase
{
    public function test_default_deny_page_and_command_without_permission(): void
    {
        $org = $this->org();
        $staff = $this->member($org, 'general');
        $other = $this->member($org, 'general');

        $this->as($staff)->get('/iam/users')->assertForbidden();
        $this->get('/iam/roles')->assertForbidden();
        // A manually "enabled" button still hits the server check.
        $this->post("/iam/commands/users/detail/lock/{$other->id}", ['reason' => 'trying anyway'])->assertForbidden();
        $this->assertNull($other->fresh()->locked_at);
        $this->assertDatabaseHas('iam_audit_logs', ['actor_id' => $staff->user_id, 'outcome' => 'denied']);
    }

    public function test_self_service_works_without_any_admin_role(): void
    {
        $staff = $this->member($this->org(), 'general');
        $this->as($staff)->get('/account/profile')->assertOk();
        $this->patch('/iam/commands/profile/edit', ['name' => 'New Name', 'phone' => '+8801711111111'])->assertRedirect();
        $this->assertSame('New Name', $staff->user->fresh()->name);
    }

    public function test_explicit_deny_overrides_allow_from_another_role(): void
    {
        $org = $this->org();
        $viewer = $this->role($org, 'viewer', ['iam.users.view']);
        $blocker = $this->role($org, 'blocker', [], ['iam.users.view']);
        $m = $this->member($org, 'general', [[$viewer, [['organization', $org->id]]], [$blocker, [['organization', $org->id]]]]);

        $this->as($m)->get('/iam/users')->assertForbidden();
    }

    public function test_grant_requires_matching_scope(): void
    {
        $org = $this->org();
        $p1 = $this->location($org, 'property', 'Tower One');
        $p2 = $this->location($org, 'property', 'Tower Two');
        $viewer = $this->role($org, 'scoped_viewer', ['iam.users.view']);
        $worker = $this->role($org, 'worker', ['property.units.view']);
        $manager = $this->member($org, 'general', [[$viewer, [['property', $p1]]]]);
        $inside = $this->member($org, 'general', [[$worker, [['property', $p1]]]]);
        $outside = $this->member($org, 'general', [[$worker, [['property', $p2]]]]);

        $this->as($manager)->get("/iam/users/{$inside->id}")->assertOk();
        // Out-of-scope records are indistinguishable from non-existent ones (no existence disclosure).
        $this->get("/iam/users/{$outside->id}")->assertNotFound();

        $ids = collect($this->inertia()->get('/iam/users')->json('props.users.data'))->pluck('id');
        $this->assertTrue($ids->contains($inside->id));
        $this->assertFalse($ids->contains($outside->id));
    }

    public function test_expired_or_future_assignment_grants_nothing(): void
    {
        $org = $this->org();
        $viewer = $this->role($org, 'viewer', ['iam.users.view']);
        $expired = $this->member($org, 'general', [[$viewer, [['organization', $org->id]], ['expires_at' => now()->subMinute()]]]);
        $future = $this->member($org, 'general', [[$viewer, [['organization', $org->id]], ['starts_at' => now()->addDay()]]]);

        $this->as($expired)->get('/iam/users')->assertForbidden();
        $this->as($future)->get('/iam/users')->assertForbidden();
    }

    public function test_navigation_only_lists_permitted_pages(): void
    {
        $org = $this->org();
        $viewer = $this->role($org, 'viewer', ['iam.users.view']);
        $m = $this->member($org, 'general', [[$viewer, [['organization', $org->id]]]]);

        $nav = collect($this->as($m)->inertia()->get('/account/profile')->json('props.nav'))->flatMap(fn ($g) => collect($g['items'])->pluck('id'));
        $this->assertTrue($nav->contains('users'));
        $this->assertFalse($nav->contains('roles'));
        $this->assertFalse($nav->contains('security'));
    }

    public function test_admin_cannot_grant_beyond_own_authority(): void
    {
        $org = $this->org();
        $limited = $this->role($org, 'user_admin', ['iam.users.view', 'iam.roles.view', 'iam.roles.assign', 'property.units.view']);
        $powerful = $this->role($org, 'powerful', ['iam.users.view', 'iam.security.view', 'iam.password-policy.configure']);
        $admin = $this->member($org, 'admin', [[$limited, [['organization', $org->id]]]]);
        $target = $this->member($org, 'general');

        $this->confirmed($admin)->post("/iam/commands/roles/detail/assign/{$powerful->id}", [
            'membership_id' => $target->id, 'scope' => [['type' => 'organization', 'id' => $org->id]], 'reason' => 'escalation attempt',
        ])->assertSessionHasErrors();

        $this->assertFalse(RoleAssignment::where('membership_id', $target->id)->where('role_id', $powerful->id)->exists());
    }

    public function test_admin_cannot_assign_roles_to_self(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $role = $this->role($org, 'extra', ['iam.users.view']);

        $this->confirmed($admin)->post("/iam/commands/roles/detail/assign/{$role->id}", [
            'membership_id' => $admin->id, 'scope' => [['type' => 'organization', 'id' => $org->id]], 'reason' => 'self escalation',
        ])->assertSessionHasErrors();
        $this->assertFalse(RoleAssignment::where('membership_id', $admin->id)->where('role_id', $role->id)->exists());
    }

    public function test_last_super_admin_cannot_be_deactivated_or_archived(): void
    {
        $org = $this->org();
        $sa = $this->orgAdmin($org, 'super_admin');
        $sa2 = $this->orgAdmin($org, 'super_admin');

        // sa deactivates sa2 (allowed, another SA remains) ...
        $this->confirmed($sa)->post("/iam/commands/users/detail/deactivate/{$sa2->id}", ['reason' => 'rotation test'])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $sa2->fresh()->status);

        // ... then a remaining-last SA cannot be removed via the service invariant.
        $this->expectException(\EstateOS\IAM\Exceptions\DomainRuleException::class);
        app(\EstateOS\IAM\Services\UserLifecycleService::class)->assertNotLastSuperAdmin($sa->fresh());
    }

    public function test_protected_role_permissions_cannot_be_edited(): void
    {
        $org = $this->org();
        $sa = $this->orgAdmin($org, 'super_admin');
        $role = $this->systemRole('org_admin');

        $this->confirmed($sa)->post('/iam/commands/permissions/configure', [
            'role_id' => $role->id, 'version' => $role->version, 'changes' => [['key' => 'iam.users.view', 'effect' => 'deny']],
        ])->assertSessionHasErrors();
        $this->assertSame('allow', DB::table('iam_role_permissions')->join('iam_permissions', 'iam_permissions.id', '=', 'permission_id')
            ->where('role_id', $role->id)->where('key', 'iam.users.view')->value('effect'));
    }

    public function test_step_up_is_required_for_sensitive_commands(): void
    {
        $org = $this->org();
        $admin = $this->orgAdmin($org);
        $staff = $this->member($org, 'general');

        $this->as($admin)->from('/iam/users')->post("/iam/commands/users/detail/reset-password/{$staff->id}")
            ->assertSessionHasErrors('step_up');
    }

    public function test_permission_change_takes_effect_on_next_request(): void
    {
        $org = $this->org();
        $sa = $this->orgAdmin($org, 'super_admin');
        $viewer = $this->role($org, 'viewer', ['iam.users.view']);
        $m = $this->member($org, 'general', [[$viewer, [['organization', $org->id]]]]);

        $this->as($m)->get('/iam/users')->assertOk();
        $this->confirmed($sa)->post('/iam/commands/permissions/configure', [
            'role_id' => $viewer->id, 'version' => $viewer->fresh()->version, 'changes' => [['key' => 'iam.users.view', 'effect' => 'inherit']], 'reason' => 'remove',
        ])->assertSessionHasNoErrors();
        $this->as($m)->get('/iam/users')->assertForbidden();
    }
}

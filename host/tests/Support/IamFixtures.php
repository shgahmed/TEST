<?php

namespace Tests\Support;

use App\Models\User;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\Organization;
use EstateOS\IAM\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Small synthetic fixtures for feature tests. Writes straight to tables (like an
 * installer would) so the code under test is exercised only through HTTP/services.
 */
trait IamFixtures
{
    /** Test-only password; never used outside the test database. */
    protected string $password = 'synthetic-test-passphrase-0001';

    protected function org(string $code = 'acme', string $name = 'Acme Estates'): Organization
    {
        return Organization::create(['code' => $code, 'name' => $name, 'status' => 'active', 'timezone' => 'Asia/Dhaka']);
    }

    protected function location(Organization $org, string $type, string $name, ?int $parent = null): int
    {
        $path = $parent ? DB::table('locations')->where('id', $parent)->value('path').$parent.'/' : '/';

        return DB::table('locations')->insertGetId([
            'organization_id' => $org->id, 'parent_id' => $parent, 'type' => $type, 'name' => $name, 'path' => $path,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function systemRole(string $code): Role
    {
        return Role::whereNull('organization_id')->where('code', $code)->firstOrFail();
    }

    /** @param array<string> $allow @param array<string> $deny */
    protected function role(Organization $org, string $code, array $allow, array $deny = []): Role
    {
        $role = Role::create(['organization_id' => $org->id, 'code' => $code, 'name' => Str::headline($code), 'status' => 'active']);
        foreach ([['allow', $allow], ['deny', $deny]] as [$effect, $keys]) {
            foreach ($keys as $key) {
                $pid = DB::table('iam_permissions')->where('key', $key)->value('id') ?? throw new \RuntimeException("Unknown permission $key");
                DB::table('iam_role_permissions')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $pid], ['effect' => $effect, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $role;
    }

    /**
     * @param array<array{0: Role, 1: array<array{0:string,1:int,2?:string}>, 2?: array}> $roles  [role, scope entries, extra assignment columns]
     */
    protected function member(Organization $org, string $type = 'general', array $roles = [], array $attrs = [], ?User $user = null): Membership
    {
        $user ??= User::create([
            'name' => $attrs['name'] ?? fake()->name(),
            'email' => $attrs['email'] ?? Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make($this->password),
        ]);
        if (in_array($type, ['super_admin', 'admin'], true) && ($attrs['mfa'] ?? true)) {
            $user->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['code-one-0001'])), 'two_factor_confirmed_at' => now()])->save();
        }
        DB::table('iam_user_profiles')->insertOrIgnore(['user_id' => $user->id, 'phone' => $attrs['phone'] ?? '+8801700000000', 'employee_id' => $attrs['employee_id'] ?? 'EMP-'.$user->id, 'remarks' => $attrs['remarks'] ?? 'internal note', 'created_at' => now(), 'updated_at' => now()]);
        $m = Membership::create([
            'organization_id' => $org->id, 'user_id' => $user->id, 'user_type' => $type, 'status' => $attrs['status'] ?? 'active',
            'starts_at' => $attrs['starts_at'] ?? now()->subDay(), 'expires_at' => $attrs['expires_at'] ?? null,
            'locked_at' => $attrs['locked_at'] ?? null, 'locked_until' => $attrs['locked_until'] ?? null,
        ]);
        foreach ($roles as $r) {
            $this->assignRole($m, $r[0], $r[1], $r[2] ?? []);
        }
        $this->assignRole($m, $this->systemRole('self_service'), [['organization', $org->id, 'own']]);

        return $m->fresh();
    }

    protected function assignRole(Membership $m, Role $role, array $scope, array $extra = []): int
    {
        $set = DB::table('iam_scope_sets')->insertGetId(['organization_id' => $m->organization_id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($scope as $s) {
            DB::table('iam_scope_entries')->insert(['scope_set_id' => $set, 'resource_type' => $s[0], 'resource_id' => $s[1], 'include_descendants' => true,
                'ownership_mode' => $s[2] ?? 'any', 'created_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('iam_role_assignments')->insertGetId([
            'organization_id' => $m->organization_id, 'membership_id' => $m->id, 'role_id' => $role->id, 'scope_set_id' => $set,
            'starts_at' => $extra['starts_at'] ?? now()->subDay(), 'expires_at' => $extra['expires_at'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Super admin + org-wide org_admin of a fresh organization, with MFA enrolled. */
    protected function orgAdmin(Organization $org, string $type = 'admin'): Membership
    {
        return $this->member($org, $type, [[$this->systemRole($type === 'super_admin' ? 'super_admin' : 'org_admin'), [['organization', $org->id]]]]);
    }

    protected function as(Membership $m): static
    {
        return $this->actingAs($m->user)->withSession(['iam.organization_id' => $m->organization_id, 'iam.authenticated_at' => time()]);
    }

    protected function inertia(): static
    {
        $version = (string) (new \App\Http\Middleware\HandleInertiaRequests)->version(request());

        return $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest']);
    }

    /** Mark password as recently confirmed so step-up commands pass. */
    protected function confirmed(Membership $m): static
    {
        return $this->as($m)->withSession(['iam.organization_id' => $m->organization_id, 'iam.authenticated_at' => time(), 'auth.password_confirmed_at' => time()]);
    }
}

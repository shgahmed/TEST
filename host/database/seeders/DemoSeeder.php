<?php

namespace Database\Seeders;

use EstateOS\IAM\Services\AuditLogger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * SYNTHETIC demo data for local development only. Figures mirror the design
 * fixtures (248 users, 216 active, 18 inactive, 5 locked, 9 expired, ~87 sessions)
 * and are NOT production metrics. Refuses to run outside local/testing.
 *
 * Named demo accounts use IAM_DEMO_PASSWORD from .env; every other synthetic
 * user gets an unusable random password.
 */
class DemoSeeder extends Seeder
{
    private array $roles = [];

    private array $loc = [];

    private int $pw = 0;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoSeeder runs only in local/testing environments.');
        }
        $demoPassword = (string) env('IAM_DEMO_PASSWORD');
        if (strlen($demoPassword) < 15) {
            throw new RuntimeException('Set IAM_DEMO_PASSWORD (15+ chars) in .env before seeding demo users.');
        }
        if (DB::table('iam_organizations')->where('code', 'demo')->exists()) {
            $this->command?->warn('Demo data already present; skipping (run migrate:fresh --seed to rebuild).');

            return;
        }
        mt_srand(20261218);
        $demoHash = Hash::make($demoPassword);
        $unusable = Hash::make(Str::random(64));
        $now = now();

        // ---------- Organizations + host hierarchy ----------
        $org = DB::table('iam_organizations')->insertGetId(['code' => 'demo', 'name' => 'EstateOS Demo Holdings', 'status' => 'active', 'timezone' => 'Asia/Dhaka', 'created_at' => $now, 'updated_at' => $now]);
        $org2 = DB::table('iam_organizations')->insertGetId(['code' => 'northwind', 'name' => 'Northwind Realty', 'status' => 'active', 'timezone' => 'Asia/Dhaka', 'created_at' => $now, 'updated_at' => $now]);

        $tree = [
            'CasaBleu Properties' => ['Riverside Towers' => ['Tower A', 'Tower B'], 'Maple Heights' => ['Block 1', 'Block 2']],
            'Greenline Estates' => ['Oakwood Plaza' => ['Main Building'], 'Lakeview Residency' => ['North Wing', 'South Wing']],
        ];
        foreach ($tree as $company => $properties) {
            $c = $this->location($org, null, 'company', $company);
            foreach ($properties as $property => $buildings) {
                $p = $this->location($org, $c, 'property', $property);
                foreach ($buildings as $building) {
                    $b = $this->location($org, $p, 'building', "$property — $building");
                    foreach ([1, 2, 3] as $floor) {
                        $f = $this->location($org, $b, 'floor', "$building · Floor $floor");
                        foreach (['A', 'B'] as $u) {
                            $this->location($org, $f, 'unit', "$building · Unit {$floor}0{$u}");
                        }
                    }
                }
            }
        }
        $nwc = $this->location($org2, null, 'company', 'Northwind Holdings');
        $nwp = $this->location($org2, $nwc, 'property', 'Harbor Point');
        $this->location($org2, $nwp, 'building', 'Harbor Point — Main');

        // ---------- Tenant roles (editable) ----------
        $perm = DB::table('iam_permissions')->pluck('id', 'key');
        $sys = DB::table('iam_roles')->whereNull('organization_id')->pluck('id', 'code');
        $this->roles = $sys->all();
        $define = function (int $orgId, string $code, string $name, string $desc, array $patterns, array $deny = []) use ($perm, $now) {
            $id = DB::table('iam_roles')->insertGetId(['organization_id' => $orgId, 'code' => $code, 'name' => $name, 'description' => $desc, 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($perm as $key => $pid) {
                foreach ($patterns as $pat) {
                    if (fnmatch($pat, $key)) {
                        DB::table('iam_role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => $pid, 'effect' => in_array($key, $deny, true) ? 'deny' : 'allow', 'created_at' => $now, 'updated_at' => $now]);
                    }
                }
            }
            foreach ($deny as $key) {
                DB::table('iam_role_permissions')->updateOrInsert(['role_id' => $id, 'permission_id' => $perm[$key]], ['effect' => 'deny', 'created_at' => $now, 'updated_at' => $now]);
            }

            return $id;
        };
        $this->roles['property_manager'] = $define($org, 'property_manager', 'Property Manager', 'Manages assigned properties, tenants and leases.',
            ['property.setup.*', 'property.buildings.*', 'property.units.*', 'property.tenants.*', 'property.leases.*', 'property.rent.view', 'property.rent.export', 'property.maintenance.*', 'property.expenses.view'],
            ['property.setup.delete', 'property.buildings.delete', 'property.units.delete', 'property.tenants.delete']);
        $this->roles['building_manager'] = $define($org, 'building_manager', 'Building Manager', 'Operates assigned buildings; verifies expenses.',
            ['property.buildings.view', 'property.buildings.edit', 'property.units.view', 'property.units.edit', 'property.tenants.view', 'property.tenants.edit', 'property.leases.view', 'property.maintenance.*', 'property.expenses.view', 'property.expenses.create', 'property.rent.view']);
        $this->roles['accountant'] = $define($org, 'accountant', 'Accountant', 'Rent collection, expenses and financial reports for assigned properties.',
            ['property.rent.*', 'property.expenses.*', 'property.reports.*', 'property.tenants.view', 'property.leases.view'], ['property.expenses.approve']);
        $this->roles['maintenance'] = $define($org, 'maintenance', 'Maintenance Team', 'Work orders for assigned buildings.',
            ['property.maintenance.view', 'property.maintenance.create', 'property.maintenance.edit', 'property.units.view', 'property.buildings.view']);
        $this->roles['user_admin'] = $define($org, 'user_admin', 'User Administrator', 'Scoped IAM administration: users, assignments and sessions within assigned properties.',
            ['iam.dashboard.view', 'iam.users.*', 'iam.roles.view', 'iam.roles.assign', 'iam.roles.unassign', 'iam.data-access.*', 'iam.sessions.*', 'iam.login-history.view', 'iam.security.view'],
            ['iam.users.archive']);
        $this->roles['tenant_portal'] = $define($org, 'tenant_portal', 'Tenant Portal (External)', 'External tenants: own lease and maintenance requests only.',
            ['property.leases.view', 'property.maintenance.view', 'property.maintenance.create', 'property.rent.view']);
        $this->roles['vendor_portal'] = $define($org, 'vendor_portal', 'Vendor Portal (External)', 'External vendors: assigned maintenance work orders.',
            ['property.maintenance.view', 'property.maintenance.edit']);
        $nwManager = $define($org2, 'property_manager', 'Property Manager', 'Northwind property management.', ['property.*']);

        // Field rules: general operators see masked phone, hidden remarks.
        foreach (['property_manager', 'building_manager', 'maintenance'] as $code) {
            DB::table('iam_field_permissions')->insert([
                ['organization_id' => $org, 'role_id' => $this->roles[$code], 'membership_id' => null, 'field_key' => 'iam.user.phone', 'mode' => 'masked', 'created_at' => $now, 'updated_at' => $now],
                ['organization_id' => $org, 'role_id' => $this->roles[$code], 'membership_id' => null, 'field_key' => 'iam.user.remarks', 'mode' => 'hidden', 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
        DB::table('iam_field_permissions')->insert(['organization_id' => $org, 'role_id' => $this->roles['user_admin'], 'membership_id' => null, 'field_key' => 'iam.user.employee_id', 'mode' => 'read_only', 'created_at' => $now, 'updated_at' => $now]);

        // ---------- Users ----------
        $properties = DB::table('locations')->where('organization_id', $org)->where('type', 'property')->pluck('id', 'name');
        $buildings = DB::table('locations')->where('organization_id', $org)->where('type', 'building')->pluck('id')->all();
        $companies = DB::table('locations')->where('organization_id', $org)->where('type', 'company')->pluck('id', 'name');

        $named = [
            ['Tanveer Ahmed', 'tanveer', 'super_admin', 'active', 'super_admin', [['organization', $org]], 'Managing Director', 'Management', true],
            ['Nusrat Jahan', 'nusrat', 'admin', 'active', 'org_admin', [['organization', $org]], 'IAM Administrator', 'IT', true],
            ['Rafiq Hasan', 'rafiq', 'general', 'active', 'building_manager', [['property', $properties['Riverside Towers']]], 'Building Manager', 'Operations', true],
            ['Sadia Akter', 'sadia', 'general', 'inactive', 'accountant', [['property', $properties['Maple Heights']]], 'Accountant', 'Accounts', false],
            ['Karim Uddin', 'karim', 'general', 'active', 'maintenance', [['property', $properties['Oakwood Plaza']]], 'Maintenance Supervisor', 'Maintenance', false],
            ['Farhana Kabir', 'farhana', 'admin', 'active', 'user_admin', [['company', $companies['CasaBleu Properties']]], 'HR & Access Officer', 'Human Resources', true],
            ['Imran Chowdhury', 'imran', 'read_only', 'active', 'auditor', [['organization', $org]], 'Internal Auditor', 'Finance', false],
        ];
        $first = ['Arif', 'Mahmud', 'Tahmina', 'Shirin', 'Rakib', 'Nadia', 'Fahim', 'Sumaiya', 'Hasib', 'Rumana', 'Tanvir', 'Jannat', 'Sabbir', 'Mitu', 'Rashed', 'Lamia', 'Zahid', 'Priya', 'Omar', 'Anika', 'Shafiq', 'Rehana', 'Nayeem', 'Tania', 'Junaid', 'Afsana', 'Kamal', 'Shorna', 'Mehedi', 'Ruma'];
        $last = ['Hossain', 'Rahman', 'Islam', 'Ahmed', 'Khan', 'Chowdhury', 'Sarker', 'Akter', 'Begum', 'Uddin', 'Miah', 'Talukder', 'Siddique', 'Haque', 'Karim'];

        // Distribution (design fixture): 248 = 4 SA + 12 admin + 180 general + 52 external.
        $plan = [];
        foreach ($named as $n) {
            $plan[] = $n;
        }
        // Named rows: 1 SA, 2 admin, 3 general, 1 read-only. Synthetic rows complete 4 SA / 12 admin / 180 general(+read-only) / 52 external.
        $types = array_merge(array_fill(0, 3, 'super_admin'), array_fill(0, 10, 'admin'), array_fill(0, 176, 'general'), array_fill(0, 52, 'external'));
        // Mutually exclusive status buckets for synthetic non-super-admin rows: 17 inactive, 5 locked, 9 expired, rest active
        // (=> 216 active / 18 inactive / 5 locked / 9 expired overall).
        $nonSa = count($types) - 3;
        $statuses = array_merge(array_fill(0, 17, 'inactive'), array_fill(0, 5, 'locked'), array_fill(0, 9, 'expired'));
        $statuses = array_merge($statuses, array_fill(0, $nonSa - count($statuses), 'active'));
        $i = 0;
        $n = 0;
        foreach ($types as $idx => $type) {
            $name = $first[$i % count($first)].' '.$last[intdiv($i, count($first)) % count($last)];
            $i++;
            $status = $type === 'super_admin' ? 'active' : $statuses[(($n++) * 37) % $nonSa];
            $role = match ($type) {
                'super_admin' => 'super_admin', 'admin' => 'org_admin', 'read_only' => 'auditor',
                'external' => $idx % 3 ? 'tenant_portal' : 'vendor_portal',
                default => ['property_manager', 'building_manager', 'accountant', 'maintenance'][$idx % 4],
            };
            $scope = match (true) {
                in_array($type, ['super_admin', 'admin', 'read_only'], true) => [['organization', $org]],
                $role === 'property_manager' || $role === 'accountant' => [['property', $properties->values()[$idx % 4]]],
                default => [['building', $buildings[$idx % count($buildings)]]],
            };
            $plan[] = [$name, null, $type, $status, $role, $scope, null, null, false];
        }

        $designations = ['Property Manager', 'Building Manager', 'Accountant', 'Maintenance Technician', 'Leasing Officer', 'Facilities Coordinator'];
        $departments = ['Operations', 'Finance', 'Accounts', 'Facilities', 'Leasing', 'Maintenance'];
        $memberships = [];
        foreach ($plan as $k => [$name, $username, $type, $status, $role, $scope, $designation, $department, $isDemo]) {
            $slug = $username ?? Str::slug($name, '.').'.'.($k + 1);
            $email = $slug.'@estateos.test';
            $created = Carbon::now()->subDays(mt_rand(20, 600));
            $userId = DB::table('users')->insertGetId([
                'name' => $name, 'email' => $email, 'email_verified_at' => $created,
                'password' => $isDemo ? $demoHash : $unusable,
                'two_factor_confirmed_at' => (! $isDemo && $type !== 'external' && $k % 9 !== 0) || ($type === 'external' && $k % 2 === 0) ? $created : null,
                'created_at' => $created, 'updated_at' => $created,
            ]);
            $actualStatus = in_array($status, ['locked'], true) ? 'active' : $status;
            $expires = match (true) {
                $status === 'expired' => Carbon::now()->subDays(mt_rand(1, 60)),
                $type === 'external' => Carbon::now()->addDays(mt_rand(5, 365)),
                $k % 23 === 5 => Carbon::now()->addDays(mt_rand(3, 28)),
                default => null,
            };
            $mid = DB::table('iam_memberships')->insertGetId([
                'organization_id' => $org, 'user_id' => $userId, 'user_type' => $type, 'status' => $actualStatus,
                'starts_at' => $created, 'expires_at' => $expires,
                'locked_at' => $status === 'locked' ? Carbon::now()->subHours(mt_rand(1, 48)) : null,
                'locked_until' => null, 'lock_reason' => $status === 'locked' ? 'Repeated failed sign-in attempts' : null,
                'version' => 1, 'created_by' => null, 'created_at' => $created, 'updated_at' => $created,
            ]);
            DB::table('iam_user_profiles')->insert([
                'user_id' => $userId, 'username' => $username, 'employee_id' => $type === 'external' ? null : sprintf('EMP-%04d', 1000 + $k),
                'phone' => sprintf('+880 17%02d %03d %03d', mt_rand(0, 99), mt_rand(0, 999), mt_rand(0, 999)),
                'designation' => $designation ?? ($type === 'external' ? ($role === 'vendor_portal' ? 'Vendor' : 'Tenant') : $designations[$k % 6]),
                'department' => $department ?? ($type === 'external' ? null : $departments[$k % 6]),
                'is_platform_admin' => $type === 'super_admin',
                'last_login_at' => $status === 'active' && $k % 11 !== 3 ? Carbon::now()->subMinutes(mt_rand(5, 60 * 24 * 40)) : null,
                'password_changed_at' => $created,
                'remarks' => $k % 17 === 0 ? 'Synthetic demo record' : null,
                'created_at' => $created, 'updated_at' => $created,
            ]);
            DB::table('iam_user_preferences')->insert(['user_id' => $userId, 'locale' => 'en', 'timezone' => 'Asia/Dhaka', 'date_format' => 'd M Y', 'theme' => 'light', 'notification_channels' => json_encode(['in_app', 'email']), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('iam_status_history')->insert(['organization_id' => $org, 'membership_id' => $mid, 'from_status' => null, 'to_status' => $actualStatus, 'reason' => 'Demo seed', 'actor_id' => null, 'created_at' => $created]);
            $this->assign($org, $mid, $this->roles[$role], $scope, $created);
            $this->assign($org, $mid, $this->roles['self_service'], [['organization', $org, 'own']], $created);
            $memberships[$k] = ['id' => $mid, 'user_id' => $userId, 'name' => $name, 'status' => $status];
        }

        // Tanveer also belongs to Northwind (context switch demo); Northwind has its own users (isolation tests).
        $tanveer = $memberships[0];
        $m2 = DB::table('iam_memberships')->insertGetId(['organization_id' => $org2, 'user_id' => $tanveer['user_id'], 'user_type' => 'super_admin', 'status' => 'active', 'starts_at' => $now->copy()->subYear(), 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->assign($org2, $m2, $this->roles['super_admin'], [['organization', $org2]], $now);
        $this->assign($org2, $m2, $this->roles['self_service'], [['organization', $org2, 'own']], $now);
        foreach (['Ayesha Rahman' => 'admin', 'Daniel Brooks' => 'general', 'Mina Sato' => 'general', 'Leo Martins' => 'external', 'Grace Okafor' => 'general'] as $name => $type) {
            $uid = DB::table('users')->insertGetId(['name' => $name, 'email' => Str::slug($name, '.').'@northwind.test', 'email_verified_at' => $now, 'password' => $name === 'Ayesha Rahman' ? $demoHash : $unusable, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('iam_user_profiles')->insert(['user_id' => $uid, 'username' => $name === 'Ayesha Rahman' ? 'ayesha' : null, 'designation' => 'Staff', 'phone' => '+1 555 0100', 'created_at' => $now, 'updated_at' => $now]);
            $mid = DB::table('iam_memberships')->insertGetId(['organization_id' => $org2, 'user_id' => $uid, 'user_type' => $type, 'status' => 'active', 'starts_at' => $now->copy()->subMonths(3), 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->assign($org2, $mid, $type === 'admin' ? $this->roles['org_admin'] : $nwManager, [$type === 'admin' ? ['organization', $org2] : ['property', $nwp]], $now);
            $this->assign($org2, $mid, $this->roles['self_service'], [['organization', $org2, 'own']], $now);
        }

        // ---------- Login events (last 7 local days) ----------
        $events = [];
        $active = array_values(array_filter($memberships, fn ($m) => $m['status'] === 'active'));
        for ($d = 6; $d >= 0; $d--) {
            $day = Carbon::now('Asia/Dhaka')->startOfDay()->subDays($d);
            $success = [118, 152, 171, 160, 182, 165, 132][6 - $d];
            $failed = $d === 0 ? 12 : [6, 4, 7, 3, 5, 6, 4][6 - $d];
            for ($j = 0; $j < $success + $failed; $j++) {
                $u = $active[mt_rand(0, count($active) - 1)];
                $t = $day->copy()->addMinutes(mt_rand(7 * 60, $d === 0 ? max(7 * 60 + 1, (int) Carbon::now('Asia/Dhaka')->diffInMinutes($day)) : 21 * 60))->utc();
                $events[] = ['user_id' => $u['user_id'], 'organization_id' => $org, 'identifier_hash' => null,
                    'event' => $j < $success ? 'login_success' : 'login_failed', 'reason' => $j < $success ? null : 'invalid_password',
                    'ip_address' => '103.78.'.mt_rand(10, 250).'.'.mt_rand(1, 250), 'device' => ['Windows / Chrome', 'macOS / Safari', 'Android / Chrome', 'iOS / Safari'][mt_rand(0, 3)], 'created_at' => $t];
            }
        }
        foreach (array_chunk($events, 500) as $chunk) {
            DB::table('iam_login_events')->insert($chunk);
        }

        // ---------- Live sessions fixture (~87; they expire naturally after the idle timeout) ----------
        foreach (array_slice($active, 0, 87) as $n => $u) {
            $sid = Str::random(40);
            DB::table('sessions')->insert(['id' => $sid, 'user_id' => $u['user_id'], 'ip_address' => '103.78.24.'.($n + 10), 'user_agent' => 'Demo fixture', 'payload' => base64_encode(serialize([])), 'last_activity' => time()]);
            DB::table('iam_session_metadata')->insert(['session_hash' => hash('sha256', $sid), 'user_id' => $u['user_id'], 'organization_id' => $org,
                'ip_address' => '103.78.24.'.($n + 10), 'device' => ['Windows / Chrome', 'macOS / Safari', 'Android / Chrome'][$n % 3],
                'authenticated_at' => now()->subMinutes(mt_rand(1, 300)), 'last_seen_at' => now()->subMinutes(mt_rand(0, 10))]);
        }

        // ---------- Security alerts ----------
        foreach ([
            ['high', 'brute_force_suspected', 'Repeated failed sign-ins for Arif Hossain', $memberships[8]['user_id']],
            ['medium', 'new_device', 'Sign-in from a new device for Nusrat Jahan', $memberships[1]['user_id']],
            ['medium', 'off_hours_admin', 'Administrative sign-in outside office hours', $memberships[5]['user_id']],
        ] as [$sev, $type, $title, $uid]) {
            DB::table('iam_security_alerts')->insert(['organization_id' => $org, 'severity' => $sev, 'type' => $type, 'title' => $title, 'subject_user_id' => $uid, 'status' => 'open', 'details' => json_encode(['source' => 'demo seed']), 'created_at' => now()->subHours(mt_rand(1, 30)), 'updated_at' => now()]);
        }

        // ---------- Audit trail through the real hash-chained writer ----------
        $audit = app(AuditLogger::class);
        $tanveerId = $tanveer['user_id'];
        $modules = ['Rent & Payments' => 38, 'Maintenance' => 22, 'Tenant Management' => 18, 'Lease Management' => 12, 'Reports' => 10];
        foreach ($modules as $module => $weight) {
            for ($j = 0; $j < $weight * 4; $j++) {
                $u = $active[mt_rand(0, count($active) - 1)];
                Carbon::setTestNow(Carbon::now()->subMinutes(mt_rand(60, 60 * 24 * 25)));
                AuditLogger::resetCorrelation();
                $audit->record(['organization_id' => $org, 'actor_id' => $u['user_id'], 'actor_label' => $u['name'], 'module' => $module, 'page' => $module,
                    'action' => ['view', 'create', 'edit', 'export'][mt_rand(0, 3)], 'event' => Str::slug($module, '_').'.activity']);
                Carbon::setTestNow();
            }
        }
        $story = [
            [60 * 24 * 4 + 300, 'User Management', 'create', 'user.created', 'membership', $memberships[2]['id'], 'Rafiq Hasan', null, ['user_type' => 'general']],
            [60 * 24 * 4 + 200, 'Role & Permission', 'configure', 'role.permissions_changed', 'role', $this->roles['maintenance'], 'Maintenance Team', null, ['property.maintenance.edit' => 'allow']],
            [60 * 24 * 3 + 100, 'Role Setup', 'edit', 'role.updated', 'role', $this->roles['building_manager'], 'Building Manager', ['description' => 'Operates buildings.'], ['description' => 'Operates assigned buildings; verifies expenses.']],
            [60 * 24 + 500, 'User Management', 'deactivate', 'user.deactivate', 'membership', $memberships[3]['id'], 'Sadia Akter', ['status' => 'active'], ['status' => 'inactive']],
            [180, 'User Management', 'create', 'user.created', 'membership', $memberships[2]['id'], 'Rafiq Hasan', null, ['user_type' => 'general', 'roles' => ['Building Manager']]],
            [120, 'Role Setup', 'edit', 'role.updated', 'role', $this->roles['building_manager'], 'Building Manager', ['status' => 'inactive'], ['status' => 'active']],
        ];
        foreach ($story as [$ago, $page, $action, $event, $stype, $sid, $label, $before, $after]) {
            Carbon::setTestNow(Carbon::now()->subMinutes($ago));
            AuditLogger::resetCorrelation();
            $audit->record(['organization_id' => $org, 'actor_id' => $tanveerId, 'actor_label' => 'Tanveer Ahmed', 'module' => 'IAM', 'page' => $page,
                'action' => $action, 'event' => $event, 'subject_type' => $stype, 'subject_id' => $sid, 'subject_label' => $label, 'before' => $before, 'after' => $after,
                'reason' => 'Demo seed']);
            Carbon::setTestNow();
        }
        AuditLogger::resetCorrelation();

        $this->command?->info('Demo data seeded: '.DB::table('iam_memberships')->where('organization_id', $org)->count().' memberships in "EstateOS Demo Holdings", 6 in "Northwind Realty".');
        $this->command?->info('Demo sign-ins (password = IAM_DEMO_PASSWORD in .env): tanveer@estateos.test (Super Admin, MFA enrolment required), nusrat@estateos.test (Admin), farhana@estateos.test (scoped User Administrator), rafiq@estateos.test (Building Manager), ayesha@northwind.test (other tenant).');
    }

    private function location(int $org, ?int $parent, string $type, string $name): int
    {
        $path = $parent ? $this->loc[$parent].$parent.'/' : '/';
        $id = DB::table('locations')->insertGetId(['organization_id' => $org, 'parent_id' => $parent, 'type' => $type, 'name' => $name, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);
        $this->loc[$id] = $path;

        return $id;
    }

    private function assign(int $org, int $membershipId, int $roleId, array $scope, $at): void
    {
        $set = DB::table('iam_scope_sets')->insertGetId(['organization_id' => $org, 'label' => null, 'created_at' => $at, 'updated_at' => $at]);
        foreach ($scope as $s) {
            DB::table('iam_scope_entries')->insert(['scope_set_id' => $set, 'resource_type' => $s[0], 'resource_id' => $s[1], 'include_descendants' => true, 'ownership_mode' => $s[2] ?? 'any', 'created_at' => $at, 'updated_at' => $at]);
        }
        DB::table('iam_role_assignments')->insert(['organization_id' => $org, 'membership_id' => $membershipId, 'role_id' => $roleId, 'scope_set_id' => $set, 'starts_at' => $at, 'assigned_by' => null, 'created_at' => $at, 'updated_at' => $at]);
    }
}

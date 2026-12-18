<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Models\Organization;
use EstateOS\IAM\Models\Role;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\RoleService;
use EstateOS\IAM\Services\UserLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Documented bootstrap procedure for the first platform administrator.
 * No password is seeded: a single-use invitation link is printed to the operator's
 * terminal and emailed. Run on the server by an operator with shell access.
 */
class BootstrapAdmin extends Command
{
    protected $signature = 'iam:bootstrap-admin {email} {--name=Platform Administrator} {--org-code=default} {--org-name=Default Organization}';

    protected $description = 'Create the first Super Admin via a secure single-use invitation';

    public function handle(UserLifecycleService $users, RoleService $roles): int
    {
        $email = UserLifecycleService::normalizeEmail($this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email.');

            return self::FAILURE;
        }
        $role = Role::whereNull('organization_id')->where('code', RoleService::SUPER_ADMIN)->first();
        if (! $role) {
            $this->error('Run the IAM seeder (protected roles) first: php artisan db:seed --class="EstateOS\\IAM\\Database\\Seeders\\IamCoreSeeder"');

            return self::FAILURE;
        }

        $url = DB::transaction(function () use ($email, $roles, $users, $role) {
            $org = Organization::firstOrCreate(['code' => $this->option('org-code')], ['name' => $this->option('org-name'), 'timezone' => 'UTC']);
            $userModel = config('iam.user_model');
            $user = $userModel::firstOrCreate(['email' => $email], ['name' => $this->option('name'), 'password' => Hash::make(Str::random(64))]);
            UserProfile::firstOrCreate(['user_id' => $user->id], ['is_platform_admin' => true]);
            $m = Membership::firstOrCreate(
                ['organization_id' => $org->id, 'user_id' => $user->id],
                ['user_type' => 'super_admin', 'status' => 'pending', 'starts_at' => now()],
            );
            $roles->assign($m, $role->id, [['type' => 'organization', 'id' => $org->id]], null, null, 'Bootstrap procedure', false, false);
            $roles->assignSelfService($m);
            app(AuditLogger::class)->record([
                'organization_id' => $org->id, 'actor_id' => null, 'actor_label' => 'cli:bootstrap',
                'module' => 'IAM', 'page' => 'Bootstrap', 'action' => 'bootstrap', 'event' => 'platform_admin.bootstrapped',
                'subject_type' => 'membership', 'subject_id' => $m->id, 'subject_label' => $user->name,
            ]);

            return $users->issueInvitation($m);
        });

        $this->info('Super Admin invitation created. Single-use link (expires in '.config('iam.invitation_ttl_hours').'h):');
        $this->line($url);
        $this->warn('MFA enrolment will be required at first sign-in.');

        return self::SUCCESS;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 1: host identity adapter + tenancy (organizations, profiles, memberships).
 * The host `users` table is NOT modified; IAM data lives in iam_* tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iam_organizations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('status', 20)->default('active');
            $table->string('timezone', 64)->default('UTC');
            $table->timestamps();
        });

        Schema::create('iam_user_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('username', 64)->nullable()->unique();
            $table->string('employee_id', 64)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('designation', 120)->nullable();
            $table->string('department', 120)->nullable();
            $table->foreignId('manager_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('avatar_path')->nullable();
            $table->text('remarks')->nullable();
            $table->boolean('is_platform_admin')->default(false);
            $table->boolean('is_service_account')->default(false);
            $table->unsignedSmallInteger('failed_login_count')->default(0);
            $table->timestamp('login_locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('employee_id');
        });

        Schema::create('iam_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('user_type', 20);           // super_admin|admin|general|read_only|external
            $table->string('status', 20)->default('pending'); // pending|active|inactive|suspended|expired|archived
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->string('lock_reason', 500)->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index(['organization_id', 'status']);
            $table->index(['organization_id', 'created_at']);
            $table->index(['organization_id', 'expires_at']);
        });

        Schema::create('iam_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('iam_memberships')->restrictOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['membership_id', 'created_at']);
        });

        Schema::create('iam_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('iam_memberships')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('iam_user_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('locale', 10)->default('en');
            $table->string('timezone', 64)->default('Asia/Dhaka');
            $table->string('date_format', 20)->default('d M Y');
            $table->string('theme', 10)->default('light');
            $table->string('landing_page', 80)->nullable();
            $table->json('notification_channels')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iam_user_preferences');
        Schema::dropIfExists('iam_invitations');
        Schema::dropIfExists('iam_status_history');
        Schema::dropIfExists('iam_memberships');
        Schema::dropIfExists('iam_user_profiles');
        Schema::dropIfExists('iam_organizations');
    }
};

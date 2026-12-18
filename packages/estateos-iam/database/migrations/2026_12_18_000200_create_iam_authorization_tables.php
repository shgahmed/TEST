<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 2: permission catalog, roles, scope sets, grants, field policies.
 * Spatie Permission is intentionally not used (see docs/DECISIONS.md D-03).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iam_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 150)->unique();
            $table->string('module', 80);
            $table->string('page', 80);
            $table->string('action', 80);
            $table->string('label');
            $table->string('priority', 4)->default('P0');
            $table->boolean('is_sensitive')->default(false);
            $table->string('source', 120)->default('iam');
            $table->timestamp('deprecated_at')->nullable();
            $table->timestamps();
            $table->index(['module', 'page']);
        });

        Schema::create('iam_roles', function (Blueprint $table) {
            $table->id();
            // NULL organization = protected platform template shared by all tenants.
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('active'); // active|inactive|archived
            $table->boolean('is_protected')->default(false);
            $table->boolean('is_system')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // MySQL treats NULLs as distinct; system codes are seeded idempotently by code.
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('iam_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('iam_roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('iam_permissions')->restrictOnDelete();
            $table->string('effect', 5)->default('allow'); // allow|deny
            $table->json('conditions')->nullable();
            $table->timestamps();
            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('iam_scope_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->string('label', 160)->nullable();
            $table->timestamps();
        });

        Schema::create('iam_scope_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scope_set_id')->constrained('iam_scope_sets')->cascadeOnDelete();
            $table->string('resource_type', 40); // organization|company|branch|property|building|floor|unit|department|cost_center|project
            $table->unsignedBigInteger('resource_id');
            $table->boolean('include_descendants')->default(true);
            $table->string('ownership_mode', 12)->default('any'); // any|own|assigned
            $table->timestamps();
            $table->unique(['scope_set_id', 'resource_type', 'resource_id'], 'iam_scope_entries_unique');
            $table->index(['resource_type', 'resource_id']);
        });

        Schema::create('iam_role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('iam_memberships')->restrictOnDelete();
            $table->foreignId('role_id')->constrained('iam_roles')->restrictOnDelete();
            $table->foreignId('scope_set_id')->constrained('iam_scope_sets')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->index(['membership_id', 'revoked_at']);
            $table->index(['organization_id', 'role_id']);
            $table->index(['starts_at', 'expires_at']);
        });

        Schema::create('iam_user_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('iam_memberships')->restrictOnDelete();
            $table->foreignId('permission_id')->constrained('iam_permissions')->restrictOnDelete();
            $table->string('effect', 5);
            $table->foreignId('scope_set_id')->nullable()->constrained('iam_scope_sets')->restrictOnDelete();
            $table->json('conditions')->nullable();
            $table->string('reason', 500);
            $table->timestamp('starts_at');
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['membership_id', 'revoked_at']);
        });

        Schema::create('iam_field_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('iam_roles')->cascadeOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained('iam_memberships')->cascadeOnDelete();
            $table->string('field_key', 120);
            $table->string('mode', 10); // hidden|masked|read_only|editable
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'role_id', 'membership_id', 'field_key'], 'iam_field_permissions_unique');
        });

        Schema::create('iam_permission_versions', function (Blueprint $table) {
            $table->foreignId('organization_id')->primary()->constrained('iam_organizations')->cascadeOnDelete();
            $table->unsignedBigInteger('version')->default(1);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iam_permission_versions');
        Schema::dropIfExists('iam_field_permissions');
        Schema::dropIfExists('iam_user_permissions');
        Schema::dropIfExists('iam_role_assignments');
        Schema::dropIfExists('iam_scope_entries');
        Schema::dropIfExists('iam_scope_sets');
        Schema::dropIfExists('iam_role_permissions');
        Schema::dropIfExists('iam_roles');
        Schema::dropIfExists('iam_permissions');
    }
};

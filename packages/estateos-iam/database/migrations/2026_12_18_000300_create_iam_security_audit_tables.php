<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 3: session metadata, policies, alerts, audit, login events, outbox,
 * exports, notifications, idempotency receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iam_session_metadata', function (Blueprint $table) {
            $table->id();
            // SHA-256 of the session id: the raw id is never stored here or exposed.
            $table->char('session_hash', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('device', 255)->nullable();
            $table->timestamp('authenticated_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 120)->nullable();
            $table->index(['user_id', 'revoked_at']);
            $table->index(['organization_id', 'revoked_at']);
        });

        Schema::create('iam_security_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->string('key', 40);
            $table->json('value');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'key']);
        });

        Schema::create('iam_security_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->string('severity', 10); // low|medium|high|critical
            $table->string('type', 60);
            $table->string('title');
            $table->json('details')->nullable();
            $table->string('status', 15)->default('open'); // open|acknowledged|resolved
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 1000)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('iam_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_label', 160)->nullable();
            $table->string('module', 80);
            $table->string('page', 80)->nullable();
            $table->string('action', 80);
            $table->string('event', 120);
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 190)->nullable();
            $table->string('outcome', 10); // success|denied|failed
            $table->string('reason', 1000)->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('device', 255)->nullable();
            $table->char('session_hash', 64)->nullable();
            $table->uuid('correlation_id');
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64);
            $table->timestamp('created_at', 6);
            $table->index(['organization_id', 'created_at']);
            $table->index(['actor_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index(['organization_id', 'module', 'created_at']);
        });

        Schema::create('iam_login_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->char('identifier_hash', 64)->nullable();
            $table->string('event', 30); // login_success|login_failed|logout|lockout|mfa_failed|mfa_success
            $table->string('reason', 120)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('device', 255)->nullable();
            $table->timestamp('created_at');
            $table->index(['organization_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });

        Schema::create('iam_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->string('event', 80);
            $table->json('payload');
            $table->string('idempotency_key', 100)->unique();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['processed_at', 'id']);
        });

        Schema::create('iam_command_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('command', 80);
            $table->string('idempotency_key', 100);
            $table->json('result')->nullable();
            $table->timestamp('created_at');
            $table->unique(['user_id', 'command', 'idempotency_key'], 'iam_receipts_unique');
        });

        Schema::create('iam_exports', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('organization_id')->constrained('iam_organizations')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('type', 40);
            $table->string('permission', 150);
            $table->json('filters')->nullable();
            $table->string('status', 15)->default('queued'); // queued|running|ready|failed|expired
            $table->string('path')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['requested_by', 'created_at']);
        });

        Schema::create('iam_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('iam_organizations')->restrictOnDelete();
            $table->string('type', 60);
            $table->string('title');
            $table->string('body', 1000)->nullable();
            $table->boolean('mandatory')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        foreach (['iam_notifications', 'iam_exports', 'iam_command_receipts', 'iam_outbox', 'iam_login_events',
            'iam_audit_logs', 'iam_security_alerts', 'iam_security_policies', 'iam_session_metadata'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

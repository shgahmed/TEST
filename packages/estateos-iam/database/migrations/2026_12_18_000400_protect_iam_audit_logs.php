<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Append-only guard for audit tables. This is defence in depth against
 * application bugs and ordinary admins, not a tamper-proof guarantee: a
 * database administrator can drop triggers (spec section 11). The hash chain
 * in iam_audit_logs makes edits detectable (php artisan iam:audit-verify).
 * DELETE stays possible only for the controlled retention job.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS iam_audit_logs_no_update');
        DB::unprepared("CREATE TRIGGER iam_audit_logs_no_update BEFORE UPDATE ON iam_audit_logs FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'iam_audit_logs is append-only'");
        DB::unprepared('DROP TRIGGER IF EXISTS iam_status_history_no_update');
        DB::unprepared("CREATE TRIGGER iam_status_history_no_update BEFORE UPDATE ON iam_status_history FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'iam_status_history is append-only'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS iam_audit_logs_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS iam_status_history_no_update');
    }
};

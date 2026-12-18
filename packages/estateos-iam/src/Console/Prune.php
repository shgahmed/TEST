<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Services\SecurityPolicyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Controlled retention job: expired exports, old session metadata, login events
 * per organization retention policy. Audit logs are only pruned when retention
 * allows AND no legal hold is set. Owner must approve retention values (spec §11).
 */
class Prune extends Command
{
    protected $signature = 'iam:prune';

    protected $description = 'Apply IAM retention policies';

    public function handle(SecurityPolicyService $policies): int
    {
        foreach (DB::table('iam_exports')->where('expires_at', '<', now())->whereNotNull('path')->get() as $e) {
            Storage::disk(config('iam.exports.disk'))->delete($e->path);
            DB::table('iam_exports')->where('id', $e->id)->update(['path' => null, 'status' => 'expired']);
        }
        DB::table('iam_session_metadata')->where('last_seen_at', '<', now()->subDays(30))->delete();
        DB::table('iam_command_receipts')->where('created_at', '<', now()->subDays(7))->delete();

        $holds = false;
        $maxAuditDays = (int) config('iam.policy_defaults.retention.audit_days', 2555);
        foreach (DB::table('iam_organizations')->pluck('id') as $org) {
            $r = $policies->get((int) $org, 'retention');
            DB::table('iam_login_events')->where('organization_id', $org)->where('created_at', '<', now()->subDays($r['login_events_days']))->delete();
            $holds = $holds || $r['legal_hold'];
            $maxAuditDays = max($maxAuditDays, (int) $r['audit_days']);
        }
        // The audit hash chain is global, so only a contiguous head of the chain may be removed:
        // everything before the first record that any organization must still keep. Any legal hold stops pruning.
        if (! $holds) {
            $firstKept = DB::table('iam_audit_logs')->where('created_at', '>=', now()->subDays($maxAuditDays))->min('id');
            $n = $firstKept ? DB::table('iam_audit_logs')->where('id', '<', $firstKept)->delete() : 0;
            if ($n) {
                $this->warn("Pruned $n audit records past retention; the chain is verified from the oldest retained record.");
            }
        }
        $this->info('Retention applied.');

        return self::SUCCESS;
    }
}

<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Jobs\GenerateExport;
use EstateOS\IAM\Models\Export;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Asynchronous CSV exports (spec section 8): queued, reauthorized at generation
 * and download, expiring, audited. Columns are limited to what the requester may
 * see (field policy applied through the same query objects as the screens).
 */
class ExportService
{
    public const TYPES = [
        'users' => 'iam.users.export',
        'audit-logs' => 'iam.audit-logs.export',
        'login-history' => 'iam.login-history.export',
        'permission-history' => 'iam.permission-history.export',
        'reports.security' => 'iam.reports.security.export',
        'reports.users' => 'iam.reports.users.export',
        'reports.roles' => 'iam.reports.roles.export',
    ];

    public function __construct(
        private readonly IamContext $context,
        private readonly AuthorizationService $auth,
        private readonly AuditLogger $audit,
        private readonly Queries $queries,
    ) {}

    public function request(string $type, array $filters): Export
    {
        $permission = self::TYPES[$type] ?? abort(404);

        return DB::transaction(function () use ($type, $filters, $permission) {
            $export = Export::create([
                'organization_id' => $this->context->organizationId(),
                'requested_by' => $this->context->userId(),
                'type' => $type, 'permission' => $permission, 'filters' => $filters, 'status' => 'queued',
            ]);
            $this->audit->record([
                'module' => 'IAM', 'page' => 'Exports', 'action' => 'export', 'event' => 'export.requested',
                'subject_type' => 'export', 'subject_label' => $type, 'after' => ['filters' => $filters],
            ]);
            GenerateExport::dispatch($export->id)->afterCommit();

            return $export;
        });
    }

    /** Called by the job with a freshly reconstructed context. */
    public function generate(Export $export): void
    {
        $membership = Membership::where('organization_id', $export->organization_id)->where('user_id', $export->requested_by)->first();
        if (! $membership || ! $this->auth->decide($membership, $export->permission)->allowed) {
            $export->update(['status' => 'failed', 'error' => 'Not authorized at generation time.']);

            return;
        }
        $export->update(['status' => 'running']);
        [$headers, $rows] = $this->queries->exportRows($export->type, $membership, $export->filters ?? []);
        $path = 'iam-exports/'.$export->id.'.csv';
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, $headers, escape: '\\');
        $count = 0;
        foreach ($rows as $row) {
            fputcsv($fh, array_map([self::class, 'safeCell'], $row), escape: '\\');
            $count++;
        }
        rewind($fh);
        Storage::disk(config('iam.exports.disk'))->put($path, stream_get_contents($fh));
        fclose($fh);
        $export->update([
            'status' => 'ready', 'path' => $path, 'row_count' => $count,
            'expires_at' => now()->addMinutes((int) config('iam.exports.ttl_minutes', 60)),
        ]);
    }

    /** Neutralize spreadsheet formula injection. */
    public static function safeCell(mixed $v): string
    {
        $s = (string) ($v ?? '');

        return preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;
    }
}

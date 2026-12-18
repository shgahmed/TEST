<?php

namespace EstateOS\IAM\Jobs;

use EstateOS\IAM\Models\Export;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Services\ExportService;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Carries only ids; rebuilds and re-authorizes context (never trusts serialized session state). */
class GenerateExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(public string $exportId) {}

    public function handle(IamContext $context, ExportService $exports): void
    {
        $export = Export::find($this->exportId);
        if (! $export || $export->status !== 'queued' && $export->status !== 'running') {
            return;
        }
        $membership = Membership::where('organization_id', $export->organization_id)->where('user_id', $export->requested_by)->first();
        $user = $membership?->user;
        if (! $membership || ! $user) {
            $export->update(['status' => 'failed', 'error' => 'Requester no longer exists.']);

            return;
        }
        $context->set($user, $membership);
        try {
            $exports->generate($export);
        } finally {
            $context->clear();
        }
    }

    public function failed(\Throwable $e): void
    {
        Export::whereKey($this->exportId)->update(['status' => 'failed', 'error' => 'Generation failed.']);
    }
}

<?php

namespace EstateOS\IAM\Console;

use EstateOS\IAM\Events\IamDomainEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Relays committed outbox rows to Laravel events. Consumers must dedupe on idempotency_key. */
class DispatchOutbox extends Command
{
    protected $signature = 'iam:outbox-dispatch {--limit=200}';

    protected $description = 'Dispatch pending IAM domain events from the transactional outbox';

    public function handle(): int
    {
        $rows = DB::table('iam_outbox')->whereNull('processed_at')->where('attempts', '<', 10)->orderBy('id')->limit((int) $this->option('limit'))->get();
        $ok = 0;
        foreach ($rows as $row) {
            try {
                event(new IamDomainEvent($row->event, $row->organization_id, json_decode($row->payload, true), $row->idempotency_key));
                DB::table('iam_outbox')->where('id', $row->id)->update(['processed_at' => now(), 'attempts' => $row->attempts + 1]);
                $ok++;
            } catch (\Throwable $e) {
                DB::table('iam_outbox')->where('id', $row->id)->update(['attempts' => $row->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 490)]);
            }
        }
        $dead = DB::table('iam_outbox')->whereNull('processed_at')->where('attempts', '>=', 10)->count();
        $this->info("Dispatched $ok event(s); dead-letter rows: $dead.");

        return self::SUCCESS;
    }
}

<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Support\IamContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Command receipts: a repeated (user, command, key) returns the first result without re-running. */
class Idempotency
{
    public function __construct(private readonly IamContext $context) {}

    public function once(string $command, string $key, callable $run): array
    {
        $user = $this->context->userId();
        $existing = DB::table('iam_command_receipts')->where(['user_id' => $user, 'command' => $command, 'idempotency_key' => $key])->value('result');
        if ($existing !== null) {
            return json_decode($existing, true) + ['replayed' => true];
        }
        try {
            DB::table('iam_command_receipts')->insert(['user_id' => $user, 'command' => $command, 'idempotency_key' => $key, 'result' => null, 'created_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return ['ok' => 0, 'errors' => [['id' => null, 'error' => 'This request is already being processed.']], 'replayed' => true];
        }
        $result = $run();
        DB::table('iam_command_receipts')->where(['user_id' => $user, 'command' => $command, 'idempotency_key' => $key])->update(['result' => json_encode($result)]);

        return $result;
    }
}

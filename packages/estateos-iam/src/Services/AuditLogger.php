<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Contracts\AuditWriter;
use EstateOS\IAM\Models\AuditLog;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Append-only, hash-chained audit writer (spec section 11).
 * - Secrets are redacted before persistence.
 * - Exceptions propagate: callers run mutation + audit in one transaction, so a
 *   failed audit write rolls back the mutation (fail closed).
 */
class AuditLogger implements AuditWriter
{
    private const SECRET_PATTERN = '/pass(word)?|token|secret|recovery|two_factor|otp|remember|session_id|api_key|credential/i';

    private static ?string $correlationId = null;

    public function __construct(private readonly IamContext $context) {}

    public static function correlationId(): string
    {
        return self::$correlationId ??= (string) Str::uuid();
    }

    public static function resetCorrelation(?string $id = null): void
    {
        self::$correlationId = $id;
    }

    public function record(array $entry): void
    {
        $request = app()->bound('request') ? request() : null;
        $actorId = $entry['actor_id'] ?? ($this->context->has() ? $this->context->userId() : Auth::id());
        $orgId = array_key_exists('organization_id', $entry) ? $entry['organization_id'] : ($this->context->has() ? $this->context->organizationId() : null);
        $actorLabel = $entry['actor_label'] ?? ($actorId ? DB::table('users')->where('id', $actorId)->value('name') : 'system');

        $row = [
            'organization_id' => $orgId,
            'actor_id' => $actorId,
            'actor_label' => $actorLabel ? Str::limit($actorLabel, 155) : null,
            'module' => $entry['module'] ?? 'IAM',
            'page' => $entry['page'] ?? null,
            'action' => $entry['action'],
            'event' => $entry['event'] ?? strtolower(($entry['page'] ?? 'iam').'.'.$entry['action']),
            'subject_type' => $entry['subject_type'] ?? null,
            'subject_id' => $entry['subject_id'] ?? null,
            'subject_label' => isset($entry['subject_label']) ? Str::limit((string) $entry['subject_label'], 185) : null,
            'outcome' => $entry['outcome'] ?? 'success',
            'reason' => isset($entry['reason']) ? Str::limit((string) $entry['reason'], 995) : null,
            'before' => isset($entry['before']) ? json_encode(self::redact($entry['before'])) : null,
            'after' => isset($entry['after']) ? json_encode(self::redact($entry['after'])) : null,
            'ip_address' => $request?->ip(),
            'device' => $request ? Str::limit((string) $request->userAgent(), 250) : null,
            'session_hash' => $request && $request->hasSession() ? hash('sha256', $request->session()->getId()) : null,
            'correlation_id' => self::correlationId(),
            'created_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
        ];

        DB::transaction(function () use ($row) {
            $prev = DB::table('iam_audit_logs')->orderByDesc('id')->lockForUpdate()->value('hash');
            $row['prev_hash'] = $prev;
            $row['hash'] = self::hashRow($row);
            DB::table('iam_audit_logs')->insert($row);
        });
    }

    /** Canonical hash used for the chain and by iam:audit-verify. */
    public static function hashRow(array $row): string
    {
        $fields = ['organization_id', 'actor_id', 'module', 'page', 'action', 'event', 'subject_type', 'subject_id',
            'outcome', 'reason', 'before', 'after', 'correlation_id', 'created_at'];
        $payload = [];
        foreach ($fields as $f) {
            $v = $row[$f] ?? null;
            if (($f === 'before' || $f === 'after') && $v !== null) {
                // JSON columns are re-serialized by MySQL; hash a canonical form.
                $v = json_encode(self::canonical(json_decode($v, true)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $payload[$f] = $v === null ? null : (string) $v;
        }

        return hash('sha256', ($row['prev_hash'] ?? '').'|'.json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map([self::class, 'canonical'], $v);
    }

    public static function redact(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_PATTERN, $k)) {
                $out[$k] = '[REDACTED]';

                continue;
            }
            $out[$k] = is_array($v) ? self::redact($v) : $v;
        }

        return $out;
    }

    /** Verify the hash chain. Returns ['ok' => bool, 'checked' => int, 'broken_at' => ?int]. */
    public static function verifyChain(): array
    {
        // Anchor on the oldest retained record (retention may have removed a contiguous head of the chain).
        $prev = DB::table('iam_audit_logs')->orderBy('id')->value('prev_hash');
        $checked = 0;
        foreach (DB::table('iam_audit_logs')->orderBy('id')->lazyById(500) as $r) {
            $row = (array) $r;
            $row['created_at'] = Carbon::parse($r->created_at, 'UTC')->format('Y-m-d H:i:s.u');
            if ($r->prev_hash !== $prev || self::hashRow($row) !== $r->hash) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => $r->id];
            }
            $prev = $r->hash;
            $checked++;
        }

        return ['ok' => true, 'checked' => $checked, 'broken_at' => null];
    }
}

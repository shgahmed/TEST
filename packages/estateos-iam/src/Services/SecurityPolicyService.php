<?php

namespace EstateOS\IAM\Services;

use EstateOS\IAM\Exceptions\StaleVersionException;
use EstateOS\IAM\Models\SecurityPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Typed, versioned per-organization security configuration.
 * Each policy key has a strict schema; unknown keys are dropped.
 */
class SecurityPolicyService
{
    private array $memo = [];

    public function __construct(private readonly AuditLogger $audit) {}

    public static function schemas(): array
    {
        $types = 'in:super_admin,admin,general,read_only,external';

        return [
            'password' => [
                'min_length' => ['required', 'integer', 'min:15', 'max:64'],
                'max_length' => ['required', 'integer', 'min:64', 'max:256'],
                'compromised_check' => ['required', 'in:local,hibp,off'],
                'reset_ttl_minutes' => ['required', 'integer', 'min:10', 'max:1440'],
            ],
            'mfa' => [
                // Privileged MFA cannot be switched off from the UI (spec section 5).
                'mandatory_privileged' => ['required', 'accepted'],
                'mandatory_general' => ['required', 'boolean'],
                'recovery_codes' => ['required', 'integer', 'min:8', 'max:16'],
            ],
            'lockout' => [
                'max_attempts' => ['required', 'integer', 'min:3', 'max:20'],
                'lock_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
                'alert_threshold' => ['required', 'integer', 'min:3', 'max:100'],
            ],
            'session' => [
                'idle_minutes' => ['required', 'integer', 'min:5', 'max:240'],
                'absolute_minutes' => ['required', 'integer', 'min:30', 'max:1440'],
                'max_concurrent' => ['required', 'integer', 'min:1', 'max:20'],
            ],
            'ip_rules' => [
                'enabled' => ['required', 'boolean'],
                'allowed_cidrs' => ['present', 'array', 'max:50'],
                'allowed_cidrs.*' => ['string', 'max:49', function ($attr, $value, $fail) {
                    if (! self::validCidr($value)) {
                        $fail("$value is not a valid IPv4/IPv6 CIDR.");
                    }
                }],
                'apply_to_types' => ['present', 'array'],
                'apply_to_types.*' => [$types],
                'access_hours_enabled' => ['required', 'boolean'],
                'access_hours_start' => ['required', 'date_format:H:i'],
                'access_hours_end' => ['required', 'date_format:H:i', 'different:access_hours_start'],
                'access_days' => ['present', 'array'],
                'access_days.*' => ['integer', 'between:0,6'],
                'timezone' => ['required', 'timezone:all'],
            ],
            'account' => [
                'inactivity_days' => ['required', 'integer', 'min:7', 'max:3650'],
                'expiry_reminder_days' => ['required', 'integer', 'min:1', 'max:90'],
                'default_expiry_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            ],
            'auth' => [
                'login_with_username' => ['required', 'boolean'],
                'login_with_email' => ['required', 'accepted'],
                'sso_enabled' => ['required', 'declined'], // SSO is a P2 adapter: not available in this build
            ],
            'notifications' => [
                'channels' => ['required', 'array', 'min:1'],
                'channels.*' => ['in:in_app,email'],
                'expiry_reminders' => ['required', 'boolean'],
                'role_change_notices' => ['required', 'boolean'],
            ],
            'retention' => [
                'audit_days' => ['required', 'integer', 'min:365', 'max:7300'],
                'login_events_days' => ['required', 'integer', 'min:90', 'max:3650'],
                'export_hours' => ['required', 'integer', 'min:1', 'max:168'],
                'legal_hold' => ['required', 'boolean'],
            ],
            'user_types' => [
                '*.label' => ['required', 'string', 'max:60'],
                '*.landing' => ['required', 'string', 'max:80'],
            ],
        ];
    }

    public function get(int $orgId, string $key): array
    {
        return $this->memo["$orgId|$key"] ??= $this->load($orgId, $key)['value'];
    }

    /** @return array{value:array,version:int,updated_at:?string,updated_by:?int} */
    public function load(int $orgId, string $key): array
    {
        $defaults = config("iam.policy_defaults.$key", []);
        $row = SecurityPolicy::where('organization_id', $orgId)->where('key', $key)->first();

        return [
            'value' => $row ? array_replace($defaults, array_intersect_key($row->value, $defaults)) : $defaults,
            'version' => $row?->version ?? 0,
            'updated_at' => $row?->updated_at?->toIso8601String(),
            'updated_by' => $row?->updated_by,
        ];
    }

    public function save(int $orgId, string $key, array $input, int $expectedVersion, int $actorId, ?string $reason = null): array
    {
        $schema = self::schemas()[$key] ?? abort(404);
        $defaults = config("iam.policy_defaults.$key");
        $data = $key === 'user_types'
            ? array_intersect_key($input, $defaults)
            : array_intersect_key($input, $defaults);
        if ($key === 'user_types') {
            foreach ($data as $t => $v) {
                $data[$t] = ['label' => $v['label'] ?? '', 'landing' => $v['landing'] ?? ''];
            }
        }
        $validator = Validator::make($data, $schema);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
        foreach (['mandatory_privileged', 'login_with_email'] as $forced) {
            if (array_key_exists($forced, $data)) {
                $data[$forced] = true;
            }
        }
        if ($key === 'ip_rules') {
            $data['access_days'] = array_map('intval', $data['access_days']);
            $data['allowed_cidrs'] = array_values($data['allowed_cidrs']);
        }

        return DB::transaction(function () use ($orgId, $key, $data, $expectedVersion, $actorId, $reason) {
            $row = SecurityPolicy::where('organization_id', $orgId)->where('key', $key)->lockForUpdate()->first();
            $current = $row?->version ?? 0;
            if ($current !== $expectedVersion) {
                throw new StaleVersionException;
            }
            $before = $row?->value;
            $row ??= new SecurityPolicy(['organization_id' => $orgId, 'key' => $key, 'version' => 0]);
            $row->value = $data;
            $row->version = $current + 1;
            $row->updated_by = $actorId;
            $row->save();
            unset($this->memo["$orgId|$key"]);

            $this->audit->record([
                'organization_id' => $orgId,
                'module' => 'IAM', 'page' => 'Security policies', 'action' => 'configure',
                'event' => "policy.$key.updated", 'subject_type' => 'policy', 'subject_label' => $key,
                'reason' => $reason, 'before' => $before, 'after' => $data,
            ]);

            return $this->load($orgId, $key);
        });
    }

    public static function validCidr(string $cidr): bool
    {
        if (! str_contains($cidr, '/')) {
            return filter_var($cidr, FILTER_VALIDATE_IP) !== false;
        }
        [$ip, $bits] = explode('/', $cidr, 2);
        if (! ctype_digit($bits)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (int) $bits <= 32;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return (int) $bits <= 128;
        }

        return false;
    }

    public static function ipInCidrs(string $ip, array $cidrs): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($cidrs as $cidr) {
            [$net, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];
            $netBin = @inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = $bits === null ? strlen($bin) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            $rem = $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rem === 0) {
                return true;
            }
            $mask = chr((0xFF << (8 - $rem)) & 0xFF);
            if ((($bin[$bytes] ^ $netBin[$bytes]) & $mask) === "\0") {
                return true;
            }
        }

        return false;
    }
}

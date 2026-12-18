<?php

namespace EstateOS\IAM\Authorization;

use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\Membership;
use Illuminate\Support\Facades\DB;

/**
 * Field-level policy (spec section 3): hidden > masked > read_only > editable.
 * The most restrictive applicable rule from the viewer's active roles or their
 * own membership wins. Hidden fields are omitted, masked values transformed
 * server-side, and writes to non-editable fields are rejected.
 */
class FieldPolicy
{
    public const MODES = ['hidden' => 4, 'masked' => 3, 'read_only' => 2, 'editable' => 1];

    private array $memo = [];

    /** Registered sensitive fields (host modules may add via config('iam.fields')). */
    public static function registry(): array
    {
        return array_merge([
            'iam.user.employee_id' => ['label' => 'Employee ID', 'module' => 'User Management', 'mask' => 'tail2'],
            'iam.user.phone' => ['label' => 'Mobile number', 'module' => 'User Management', 'mask' => 'tail3'],
            'iam.user.remarks' => ['label' => 'Remarks', 'module' => 'User Management', 'mask' => 'full'],
            'iam.user.last_login_ip' => ['label' => 'Last login IP', 'module' => 'User Management', 'mask' => 'ip'],
            'iam.user.manager' => ['label' => 'Reporting manager', 'module' => 'User Management', 'mask' => 'full'],
        ], (array) config('iam.fields', []));
    }

    public function mode(Membership $viewer, string $field): string
    {
        $all = $this->modes($viewer);

        return $all[$field] ?? 'editable';
    }

    /** @return array<string,string> field => mode */
    public function modes(Membership $viewer): array
    {
        if (isset($this->memo[$viewer->id])) {
            return $this->memo[$viewer->id];
        }
        $now = now();
        $roleIds = DB::table('iam_role_assignments')
            ->where('membership_id', $viewer->id)->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->pluck('role_id')->all();

        $rows = DB::table('iam_field_permissions')
            ->where('organization_id', $viewer->organization_id)
            ->where(fn ($w) => $w->whereIn('role_id', $roleIds ?: [0])->orWhere('membership_id', $viewer->id))
            ->get(['field_key', 'mode']);

        $out = [];
        foreach ($rows as $r) {
            if (! isset($out[$r->field_key]) || self::MODES[$r->mode] > self::MODES[$out[$r->field_key]]) {
                $out[$r->field_key] = $r->mode;
            }
        }

        return $this->memo[$viewer->id] = $out;
    }

    /** Apply read policy to a [fieldKey => [attributeName, value]] map, returning attribute => value. */
    public function present(Membership $viewer, array $fields): array
    {
        $out = [];
        $registry = self::registry();
        foreach ($fields as $key => [$attr, $value]) {
            $mode = $this->mode($viewer, $key);
            if ($mode === 'hidden') {
                continue; // omitted from JSON entirely
            }
            $out[$attr] = $mode === 'masked' ? self::mask($value, $registry[$key]['mask'] ?? 'full') : $value;
        }

        return $out;
    }

    /** Reject writes to fields the actor may not edit. $changed = [fieldKey => attributeName]. */
    public function assertWritable(Membership $actor, array $changed): void
    {
        foreach ($changed as $key => $attr) {
            if ($this->mode($actor, $key) !== 'editable') {
                throw new DomainRuleException('You are not allowed to change this field.', $attr);
            }
        }
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    public static function mask(mixed $value, string $style): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $v = (string) $value;

        return match ($style) {
            'tail3' => str_repeat('•', max(strlen($v) - 3, 3)).substr($v, -3),
            'tail2' => str_repeat('•', max(strlen($v) - 2, 3)).substr($v, -2),
            'ip' => preg_replace('/\d+$/', '•••', preg_replace('/\.\d+\./', '.•••.', $v, 1)),
            default => '••••••',
        };
    }
}

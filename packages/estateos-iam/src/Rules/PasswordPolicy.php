<?php

namespace EstateOS\IAM\Rules;

use Closure;
use EstateOS\IAM\Services\SecurityPolicyService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Validator;

/**
 * NIST-style password policy (spec section 5): length 15+ (configurable, strictest
 * of the user's organizations), long passphrases allowed, compromised-password
 * check, no composition rules and no routine expiry.
 */
class PasswordPolicy implements ValidationRule
{
    public function __construct(private readonly ?int $userId = null, private readonly ?string $email = null, private readonly ?string $name = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $policy = $this->policy();
        $value = (string) $value;
        $len = mb_strlen($value);
        if ($len < $policy['min_length']) {
            $fail("The password must be at least {$policy['min_length']} characters. A passphrase of several words works well.");

            return;
        }
        if ($len > $policy['max_length']) {
            $fail("The password may not be longer than {$policy['max_length']} characters.");

            return;
        }
        $lower = mb_strtolower($value);
        if ($this->email && str_contains($lower, mb_strtolower(strstr($this->email, '@', true) ?: $this->email))) {
            $fail('The password must not contain your email address.');

            return;
        }
        if (in_array($policy['compromised_check'], ['local', 'hibp'], true) && self::inLocalList($lower)) {
            $fail('This password appears in a list of commonly used or breached passwords. Choose another.');

            return;
        }
        if ($policy['compromised_check'] === 'hibp') {
            // k-anonymity range query (only a 5-char SHA-1 prefix leaves the server).
            $v = Validator::make(['p' => $value], ['p' => [Password::min(1)->uncompromised()]]);
            if ($v->fails()) {
                $fail('This password has appeared in a data breach. Choose another.');
            }
        }
    }

    private function policy(): array
    {
        $defaults = config('iam.policy_defaults.password');
        $orgs = $this->userId ? DB::table('iam_memberships')->where('user_id', $this->userId)->pluck('organization_id')->all() : [];
        $policies = app(SecurityPolicyService::class);
        $min = $defaults['min_length'];
        $max = $defaults['max_length'];
        $check = $defaults['compromised_check'];
        foreach ($orgs as $org) {
            $p = $policies->get((int) $org, 'password');
            $min = max($min, (int) $p['min_length']);
            $max = min($max, (int) $p['max_length']);
            if ($p['compromised_check'] === 'hibp') {
                $check = 'hibp';
            }
        }

        return ['min_length' => $min, 'max_length' => max($max, $min), 'compromised_check' => $check];
    }

    public static function inLocalList(string $lower): bool
    {
        static $list = null;
        $list ??= array_flip(array_filter(array_map('trim', file(__DIR__.'/../../resources/data/common-passwords.txt') ?: [])));
        $squashed = preg_replace('/[^a-z0-9]/', '', $lower);

        return isset($list[$lower]) || isset($list[$squashed]);
    }
}

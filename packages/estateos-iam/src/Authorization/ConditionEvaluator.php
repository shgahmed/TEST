<?php

namespace EstateOS\IAM\Authorization;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Typed condition predicates (spec section 3). No eval, no raw SQL.
 *
 * Shape: {"schema": 1, "all": [ {predicate}, ... ]}
 * Predicates:
 *   {"type":"amount_lte","minor":5000000,"currency":"BDT"}     attribute amount_minor + currency
 *   {"type":"status_in","values":["draft"]}                    attribute status
 *   {"type":"owner"}                                           target owner == actor
 *   {"type":"business_hours","start":"09:00","end":"18:00","days":[1,2,3,4,5],"timezone":"Asia/Dhaka"}
 *   {"type":"valid_between","from":"2026-01-01T00:00:00Z","until":"2026-12-31T23:59:59Z"}
 *   {"type":"period_open"}                                     attribute period_closed must be false
 *
 * evaluate() returns true (satisfied), false (not satisfied) or null (unknown:
 * unknown predicate, wrong schema or missing attribute). Callers treat null as
 * "not satisfied" for allow paths and as "applies" for deny paths: unknown denies.
 */
class ConditionEvaluator
{
    public const TYPES = ['amount_lte', 'status_in', 'owner', 'business_hours', 'valid_between', 'period_open'];

    public function evaluate(?array $conditions, array $attributes, ?int $actorUserId, ?int $ownerUserId, ?CarbonImmutable $now = null): ?bool
    {
        if ($conditions === null || $conditions === []) {
            return true;
        }
        $now ??= CarbonImmutable::now('UTC');
        if (($conditions['schema'] ?? null) !== 1 || ! is_array($conditions['all'] ?? null)) {
            return null;
        }
        $unknown = false;
        foreach ($conditions['all'] as $predicate) {
            $result = $this->predicate($predicate, $attributes, $actorUserId, $ownerUserId, $now);
            if ($result === false) {
                return false;
            }
            if ($result === null) {
                $unknown = true;
            }
        }

        return $unknown ? null : true;
    }

    /** Validate a condition document before it is stored. Returns a list of error strings. */
    public function validate(?array $conditions): array
    {
        if ($conditions === null || $conditions === []) {
            return [];
        }
        $errors = [];
        if (($conditions['schema'] ?? null) !== 1) {
            $errors[] = 'Condition schema must be 1.';
        }
        foreach ((array) ($conditions['all'] ?? []) as $i => $p) {
            $type = $p['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                $errors[] = "Predicate #$i has unknown type.";

                continue;
            }
            match ($type) {
                'amount_lte' => (is_int($p['minor'] ?? null) && $p['minor'] >= 0 && preg_match('/^[A-Z]{3}$/', (string) ($p['currency'] ?? '')))
                    ?: $errors[] = "Predicate #$i needs integer minor units and ISO currency.",
                'status_in' => (is_array($p['values'] ?? null) && $p['values'] !== []) ?: $errors[] = "Predicate #$i needs status values.",
                'business_hours' => (preg_match('/^\d{2}:\d{2}$/', (string) ($p['start'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string) ($p['end'] ?? ''))
                    && in_array($p['timezone'] ?? '', timezone_identifiers_list(), true)) ?: $errors[] = "Predicate #$i needs HH:MM start/end and a valid timezone.",
                default => null,
            };
        }

        return $errors;
    }

    private function predicate(mixed $p, array $attr, ?int $actor, ?int $owner, CarbonImmutable $now): ?bool
    {
        if (! is_array($p)) {
            return null;
        }
        try {
            return match ($p['type'] ?? null) {
                'amount_lte' => $this->amount($p, $attr),
                'status_in' => array_key_exists('status', $attr) ? in_array($attr['status'], (array) $p['values'], true) : null,
                'owner' => ($actor === null || $owner === null) ? null : $actor === $owner,
                'business_hours' => $this->hours($p, $now),
                'valid_between' => $this->between($p, $now),
                'period_open' => array_key_exists('period_closed', $attr) ? ($attr['period_closed'] === false) : null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function amount(array $p, array $attr): ?bool
    {
        if (! isset($attr['amount_minor'], $attr['currency']) || ! is_int($attr['amount_minor'])) {
            return null;
        }
        if (strtoupper($attr['currency']) !== strtoupper((string) $p['currency'])) {
            return false; // a BDT limit never authorizes a USD amount
        }

        return $attr['amount_minor'] <= (int) $p['minor'];
    }

    private function hours(array $p, CarbonImmutable $now): ?bool
    {
        $local = $now->setTimezone($p['timezone']);
        $days = $p['days'] ?? [1, 2, 3, 4, 5];
        if (! in_array($local->dayOfWeek, $days, true)) {
            return false;
        }
        $hm = $local->format('H:i');

        return $hm >= $p['start'] && $hm < $p['end'];
    }

    private function between(array $p, CarbonImmutable $now): ?bool
    {
        $from = isset($p['from']) ? CarbonImmutable::parse($p['from']) : null;
        $until = isset($p['until']) ? CarbonImmutable::parse($p['until']) : null;
        if (! $from && ! $until) {
            return null;
        }

        return (! $from || $now->gte($from)) && (! $until || $now->lt($until));
    }
}

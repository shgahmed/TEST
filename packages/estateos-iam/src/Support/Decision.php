<?php

namespace EstateOS\IAM\Support;

final class Decision
{
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly array $trace = [],
    ) {}

    public static function deny(string $reason, array $trace = []): self
    {
        return new self(false, $reason, $trace);
    }

    public static function allow(string $reason, array $trace = []): self
    {
        return new self(true, $reason, $trace);
    }
}

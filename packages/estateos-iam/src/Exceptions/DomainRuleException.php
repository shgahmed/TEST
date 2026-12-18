<?php

namespace EstateOS\IAM\Exceptions;

use RuntimeException;

/** A business/security invariant refused the command (rendered as 422 with a message). */
class DomainRuleException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'command')
    {
        parent::__construct($message);
    }
}

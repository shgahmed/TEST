<?php

namespace EstateOS\IAM\Exceptions;

use RuntimeException;

/** Rendered as HTTP 409 by the package exception handler. */
class StaleVersionException extends RuntimeException
{
    public function __construct(string $message = 'This record was changed by someone else. Reload and try again.')
    {
        parent::__construct($message);
    }
}

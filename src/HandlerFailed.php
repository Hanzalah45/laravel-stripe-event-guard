<?php

namespace Hanzalah\StripeEventGuard;

use RuntimeException;

/** Thrown inside the ledger transaction when the wrapped work reports a failure, so it rolls back. */
final class HandlerFailed extends RuntimeException
{
    public function __construct(public readonly mixed $value, string $message)
    {
        parent::__construct($message);
    }
}

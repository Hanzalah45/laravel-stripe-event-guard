<?php

namespace Hanzalah\StripeEventGuard;

final class Result
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const STALE = 'stale';

    public const IN_PROGRESS = 'in_progress';

    public const FAILED = 'failed';

    public function __construct(
        public readonly string $status,
        public readonly mixed $value = null,
    ) {}
}

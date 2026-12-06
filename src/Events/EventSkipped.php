<?php

namespace Hanzalah\StripeEventGuard\Events;

final class EventSkipped
{
    /**
     * @param  array<string, mixed>  $event
     * @param  string  $reason  "duplicate" or "stale"
     */
    public function __construct(
        public readonly array $event,
        public readonly string $reason,
    ) {}
}

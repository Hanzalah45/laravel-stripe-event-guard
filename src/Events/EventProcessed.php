<?php

namespace Hanzalah\StripeEventGuard\Events;

final class EventProcessed
{
    /**
     * @param  array<string, mixed>  $event
     */
    public function __construct(
        public readonly array $event,
        public readonly string $source,
    ) {}
}

<?php

namespace Hanzalah\StripeEventGuard\Tests\Fixtures;

class RecordingHandler
{
    /** @var array<int, string> */
    public static array $calls = [];

    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        static::$calls[] = $event['id'];
    }
}

<?php

namespace Hanzalah\StripeEventGuard\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class FlakyHandler
{
    public static int $failuresLeft = 0;

    /**
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        // A write that must disappear when the handler fails.
        DB::table('stripe_guard_objects')->insert(['object_id' => 'side_effect_'.$event['id'], 'last_event_created' => 1, 'last_event_id' => $event['id']]);

        if (static::$failuresLeft > 0) {
            static::$failuresLeft--;

            throw new RuntimeException('Database deadlock while updating the invoice');
        }
    }
}

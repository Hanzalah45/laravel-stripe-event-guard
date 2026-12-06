<?php

namespace Hanzalah\StripeEventGuard\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The built-in route. Runs every handler in config('stripe-event-guard.handlers') that matches the event type.
 * Handlers run inside the ledger transaction. Dispatch queued jobs with afterCommit().
 */
class WebhookController
{
    public function __invoke(Request $request): JsonResponse
    {
        $event = json_decode($request->getContent(), true);
        $ran = 0;

        foreach ((array) config('stripe-event-guard.handlers', []) as $pattern => $handlers) {
            if (! Str::is($pattern, $event['type'])) {
                continue;
            }

            foreach ((array) $handlers as $handler) {
                app($handler)->handle($event);
                $ran++;
            }
        }

        return response()->json(['status' => 'processed', 'handlers' => $ran]);
    }
}

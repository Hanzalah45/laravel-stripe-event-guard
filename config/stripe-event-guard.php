<?php

return [

    /*
    | Endpoint signing secrets (whsec_...). By default this reads the same
    | STRIPE_WEBHOOK_SECRET that Cashier reads. While a rolled secret is still
    | active, set STRIPE_EVENT_GUARD_SECRETS to a comma separated list instead.
    | Replay signs with the first one, so put the secret your webhook route
    | (for example Cashier) checks first.
    */
    'secrets' => array_values(array_filter(array_map('trim', explode(',', (string) env('STRIPE_EVENT_GUARD_SECRETS', env('STRIPE_WEBHOOK_SECRET', '')))))),

    // Seconds a signature stays valid. Stripe's own libraries use 300.
    'tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),

    // Secret API key, only used by the replay command to read the Events API.
    'api_key' => env('STRIPE_SECRET'),

    'api_base' => env('STRIPE_EVENT_GUARD_API_BASE', 'https://api.stripe.com'),

    /*
    | Out-of-order protection. For these event types, an event older than the
    | last one already applied to the same object (data.object.id) is skipped
    | with a 200 response. Patterns use * as a wildcard. Leave empty to turn off.
    */
    'ordered_events' => [
        'customer.subscription.*',
    ],

    /*
    | Handlers for the built-in route (Route::guardedStripeWebhooks).
    | Map an event type, or *, to a class with handle(array $event): void.
    | Not used when you put the middleware in front of Cashier or your own controller.
    */
    'handlers' => [
        // 'invoice.paid' => App\Stripe\HandleInvoicePaid::class,
    ],

    // Database connection and table names.
    'connection' => env('STRIPE_EVENT_GUARD_DB_CONNECTION'),
    'events_table' => 'stripe_guard_events',
    'objects_table' => 'stripe_guard_objects',

    'replay' => [
        // Path of the webhook route that replayed events are sent through.
        'path' => env('STRIPE_EVENT_GUARD_REPLAY_PATH', '/stripe/webhook'),
    ],
];

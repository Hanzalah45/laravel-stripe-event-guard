# Laravel Stripe Event Guard

[![tests](https://github.com/Hanzalah45/laravel-stripe-event-guard/actions/workflows/tests.yml/badge.svg)](https://github.com/Hanzalah45/laravel-stripe-event-guard/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE.md)

Stripe sends the same event more than once. It sends events out of order. And when your endpoint is down for longer than its retry window, the events are simply missed. Stripe says all three things in its own webhook docs. Most of the Laravel payment bugs I get hired to fix come back to one of them.

This package sits in front of the webhook code you already have, whether that is Laravel Cashier, spatie/laravel-stripe-webhooks or your own controller, and handles all three:

- **Each event runs once.** The event id is claimed in the same database transaction as your handler. If the handler fails, the claim rolls back too, so Stripe's next retry runs it again. A retry of an event that already worked gets a 200 and nothing runs.
- **Old events do not overwrite new state.** For the event types you choose (subscriptions by default), an event older than the last one applied to the same object is skipped.
- **Missed events come back.** `php artisan stripe-guard:replay` reads the Stripe Events API and sends every event you never handled through your own webhook route, signed, oldest first. Run it on a schedule.

## Why not just store the event id?

That is the usual fix, and it has a hole. You insert the id, then run the handler. The handler throws, say a deadlock. You return 500, Stripe retries, the retry finds the id already stored and returns 200. The event is now marked as handled and it never was.

Here the claim, your handler's database writes and the "processed" mark all commit together or not at all. A failed attempt is still logged, with the error and the number of attempts, so you can see it.

## How it compares

| | Cashier | spatie/laravel-stripe-webhooks | This package |
| --- | --- | --- | --- |
| Verifies the signature | Yes | Yes | Yes, before anything is stored |
| Skips an event id it already handled | No | Yes, by looking for a stored call first | Yes, with a unique key and a row lock |
| Two copies arriving at the same moment | Both run | Both can pass the lookup | One runs. The other waits, then gets a duplicate reply or a 409 that Stripe retries |
| A failed handler is retried by Stripe | Yes | No, the retry finds the stored call. You retry from the queue | Yes, the claim rolls back with the failure |
| Skips events that arrive out of order | No | No | Yes, per object |
| Replays events your endpoint missed | No | No | Yes, from the Events API |

It does not replace either of them. It works with both.

## Install

The package is not on Packagist yet. Until it is, add the GitHub repository first:

```bash
composer config repositories.stripe-event-guard vcs https://github.com/Hanzalah45/laravel-stripe-event-guard
composer require hanzalah45/laravel-stripe-event-guard:^1.0
php artisan migrate
```

Laravel 12 and 13. PHP 8.2 or newer.

Add the secrets to `.env`:

```dotenv
STRIPE_WEBHOOK_SECRET=whsec_...
# Only needed for the replay command
STRIPE_SECRET=sk_live_...
```

Cashier reads the same `STRIPE_WEBHOOK_SECRET`, so one value serves both. While a rolled secret is still active, list both in `STRIPE_EVENT_GUARD_SECRETS`, comma separated, and put the one your webhook route checks first, because replay signs with it.

To change table names or the ordered event types:

```bash
php artisan vendor:publish --tag=stripe-event-guard-config
```

## Use it with Laravel Cashier

Tell Cashier not to register its own route, then register it yourself with the middleware. In `AppServiceProvider::register()`:

```php
use Laravel\Cashier\Cashier;

Cashier::ignoreRoutes();
```

In `routes/web.php`:

```php
use Laravel\Cashier\Http\Controllers\WebhookController;

Route::post('stripe/webhook', [WebhookController::class, 'handleWebhook'])
    ->middleware('stripe.guard')
    ->name('cashier.webhook');
```

Keep `stripe/webhook` excluded from CSRF in `bootstrap/app.php`, as Cashier's docs show.

## Use it with spatie/laravel-stripe-webhooks

```php
Route::stripeWebhooks('stripe-webhook')->middleware('stripe.guard');
```

Duplicates, including two copies at the same moment, and stale events are stopped before spatie stores the call. Spatie processes calls on a queue, so a job that fails later is retried by your queue, not by Stripe. The replay command still works, because it goes through the same route.

## Use the built-in route

If you have neither, the package has a small route of its own:

```php
// routes/web.php or routes/api.php
Route::guardedStripeWebhooks('stripe/webhook');
```

Map event types to handler classes in `config/stripe-event-guard.php`:

```php
'handlers' => [
    'invoice.paid' => App\Stripe\MarkInvoicePaid::class,
    'customer.subscription.*' => App\Stripe\SyncSubscription::class,
],
```

```php
namespace App\Stripe;

class MarkInvoicePaid
{
    public function handle(array $event): void
    {
        $invoice = $event['data']['object'];

        Order::where('stripe_invoice_id', $invoice['id'])->update(['status' => 'paid']);
    }
}
```

Handlers run inside the transaction. Send emails or slow work from a queued job dispatched with `->afterCommit()`, so a rolled back attempt never sends anything.

## Replay missed events

```bash
# What did we miss in the last 24 hours?
php artisan stripe-guard:replay --dry-run

# Replay them
php artisan stripe-guard:replay

# Only events Stripe could not deliver, for two types, over 3 days
php artisan stripe-guard:replay --since=3d --undelivered --type=invoice.paid --type=customer.subscription.updated
```

Each missed event is signed with your secret and sent through your real webhook route inside the app, so Cashier, spatie or your own handlers run exactly as they do for a live delivery. Events you already handled are skipped, so it is safe to schedule:

```php
// routes/console.php
Schedule::command('stripe-guard:replay --since=6h')->hourly();
```

Stripe keeps events for 30 days, so that is as far back as replay can go. `--undelivered` uses the Events API `delivery_success=false` filter, which Stripe recommends for recovering from an outage.

## Out-of-order events

Stripe does not promise delivery order. A `customer.subscription.updated` from before a cancellation can arrive after `customer.subscription.deleted`, and a naive handler brings the subscription back to life.

For event types in `ordered_events` (default `customer.subscription.*`), the guard remembers the `created` time of the last event applied to each object. An older event for the same object gets a 200 and is skipped. Events from the same second are not skipped, because Stripe times are in whole seconds. For anything where exact state matters, fetch the object from the API in your handler as well.

Add types carefully. If you list `invoice.*`, a late `invoice.created` after `invoice.paid` is skipped, which is right for syncing state and wrong if you send an email from it.

## What the route returns

| Case | Status | Body |
| --- | --- | --- |
| Bad or old signature | 400 | `Invalid Stripe signature.` |
| New event, handler worked | Your handler's response | |
| Handler failed | Your handler's response, for example 500 | Stripe retries |
| Already handled | 200 | `{"status":"duplicate"}` |
| Older than the last event for that object | 200 | `{"status":"stale"}` |
| Same event in flight in another request | 409 | Stripe retries |

## Housekeeping

```bash
php artisan stripe-guard:prune --days=90
```

Deletes handled events older than the given days. Failed events are kept. The minimum is 31 days, so replay never sends an event that was handled and then pruned.

Listen for `Hanzalah\StripeEventGuard\Events\EventProcessed` and `EventSkipped` (with a `reason` of `duplicate` or `stale`) if you want metrics or logs.

## Good to know

- The tests run on SQLite. The guard uses row locks and a unique key on the event id, which MySQL and PostgreSQL both support.
- Your handler's database work runs inside the guard's transaction. Calls to outside services, like email or another API, are not rolled back. Queue them after commit.
- Replayed events come from the Events API. If your webhook endpoint is pinned to a different API version than your account, the payload shape can differ.

## Testing

```bash
composer install
vendor/bin/phpunit
```

The signature tests use a header made by Stripe's own Node library, so the check is proven against Stripe's scheme, not only against itself.

## About me

I am Hanzalah Seikhai, a Stripe certified Professional Payments Developer. I fix and build Stripe subscriptions, Stripe Connect and webhooks, and also PayPal, Square, Braintree, Razorpay, Authorize.Net and custom gateway integrations, in Laravel, Node.js, Next.js, Python and WordPress.

- Free tool: [Stripe webhook signature checker](https://hanzalah-seikhai.vercel.app/tools/stripe-webhook-signature-checker/), which also checks Paddle, Razorpay, Shopify, Square and Paystack
- Handlers for other stacks: [stripe-webhook-examples](https://github.com/Hanzalah45/stripe-webhook-examples)
- Hire me: [Hire a Stripe developer](https://hanzalah-seikhai.vercel.app/stripe-developer/) or [Upwork](https://www.upwork.com/freelancers/~01b3e216db1f39f00b), portfolio [hanzalah-seikhai.vercel.app](https://hanzalah-seikhai.vercel.app)

Found a bug or have an idea? Open an issue.

## License

MIT. See [LICENSE.md](LICENSE.md).

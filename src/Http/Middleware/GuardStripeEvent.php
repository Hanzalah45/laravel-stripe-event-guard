<?php

namespace Hanzalah\StripeEventGuard\Http\Middleware;

use Closure;
use Hanzalah\StripeEventGuard\Ledger;
use Hanzalah\StripeEventGuard\Result;
use Hanzalah\StripeEventGuard\Signature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Put this in front of any Stripe webhook route: Cashier, spatie/laravel-stripe-webhooks or your own.
 * It checks the signature first, so a forged request can never claim a real event id.
 */
class GuardStripeEvent
{
    public const REPLAY_HEADER = 'X-Stripe-Event-Guard-Replay';

    public function __construct(private readonly Ledger $ledger) {}

    public function handle(Request $request, Closure $next): Response
    {
        $secrets = (array) config('stripe-event-guard.secrets', []);

        if ($secrets === []) {
            throw new RuntimeException('Set STRIPE_WEBHOOK_SECRET before using the stripe.guard middleware.');
        }

        $payload = $request->getContent();

        if (! Signature::verify($payload, $request->header('Stripe-Signature'), $secrets, (int) config('stripe-event-guard.tolerance', 300))) {
            return new JsonResponse(['message' => 'Invalid Stripe signature.'], 400);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || empty($event['id']) || empty($event['type'])) {
            return new JsonResponse(['message' => 'Not a Stripe event.'], 400);
        }

        $source = $request->headers->has(self::REPLAY_HEADER) ? 'replay' : 'webhook';

        $result = $this->ledger->run(
            $event,
            $source,
            fn () => $next($request),
            fn ($response) => $response instanceof Response && $response->getStatusCode() >= 400,
        );

        return match ($result->status) {
            Result::DUPLICATE => new JsonResponse(['status' => 'duplicate']),
            Result::STALE => new JsonResponse(['status' => 'stale']),
            Result::IN_PROGRESS => new JsonResponse(['status' => 'in_progress'], 409),
            default => $result->value,
        };
    }
}

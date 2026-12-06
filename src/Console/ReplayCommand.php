<?php

namespace Hanzalah\StripeEventGuard\Console;

use Hanzalah\StripeEventGuard\Http\Middleware\GuardStripeEvent;
use Hanzalah\StripeEventGuard\Ledger;
use Hanzalah\StripeEventGuard\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Lists events from the Stripe Events API and sends the ones you never handled
 * through your own webhook route, signed, oldest first. Already handled events
 * are skipped, so it is safe to run on a schedule.
 */
class ReplayCommand extends Command
{
    protected $signature = 'stripe-guard:replay
        {--since=24h : How far back to look, for example 90m, 24h or 7d. Stripe keeps events for 30 days}
        {--type=* : Only these event types. Repeat the option for more than one}
        {--undelivered : Only events Stripe has not yet delivered to at least one of your endpoints}
        {--dry-run : List the missed events without replaying them}';

    protected $description = 'Replay Stripe events your app missed, through your own webhook route';

    public function handle(Ledger $ledger, Kernel $kernel): int
    {
        $key = config('stripe-event-guard.api_key');
        $secret = config('stripe-event-guard.secrets')[0] ?? null;

        if (! $key) {
            $this->error('Set STRIPE_SECRET so the command can read the Stripe Events API.');

            return self::FAILURE;
        }

        if (! $secret && ! $this->option('dry-run')) {
            $this->error('Set STRIPE_WEBHOOK_SECRET so replayed events can be signed.');

            return self::FAILURE;
        }

        $seconds = $this->parseSince((string) $this->option('since'));

        if ($seconds === null) {
            $this->error('Use --since like 90m, 24h or 7d.');

            return self::FAILURE;
        }

        if ($seconds > 30 * 86400) {
            $this->warn('Stripe only lists events from the last 30 days. Looking back 30 days.');
            $seconds = 30 * 86400;
        }

        $events = $this->fetch($key, now()->getTimestamp() - $seconds);

        if ($events === null) {
            return self::FAILURE;
        }

        $handled = array_flip($ledger->handledAmong(array_map(fn ($e) => $e->id, $events)));
        $missed = array_values(array_filter($events, fn ($e) => ! isset($handled[$e->id])));

        $this->line(sprintf('Found %d events, %d already handled, %d missed.', count($events), count($handled), count($missed)));

        if ($missed === []) {
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(['Event', 'Type', 'Created'], array_map(
                fn ($e) => [$e->id, $e->type, date('Y-m-d H:i:s', $e->created).' UTC'],
                $missed,
            ));

            return self::SUCCESS;
        }

        $path = (string) config('stripe-event-guard.replay.path', '/stripe/webhook');
        $failed = 0;

        foreach ($missed as $event) {
            $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $request = Request::create($path, 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => Signature::sign($body, $secret),
                'HTTP_'.strtoupper(str_replace('-', '_', GuardStripeEvent::REPLAY_HEADER)) => '1',
            ], $body);

            $status = $kernel->handle($request)->getStatusCode();
            $ok = $status >= 200 && $status < 300;
            $failed += $ok ? 0 : 1;

            $this->line(sprintf('%s %s %s', $ok ? 'replayed' : 'failed  ', $event->id, $event->type).($ok ? '' : ' (HTTP '.$status.')'));
        }

        $this->line(sprintf('Done. %d replayed, %d failed.', count($missed) - $failed, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<int, object>|null Events, oldest first.
     */
    private function fetch(string $key, int $since): ?array
    {
        $query = ['limit' => 100, 'created' => ['gte' => $since]];

        if ($types = array_values(array_filter((array) $this->option('type')))) {
            $query['types'] = $types;
        }

        if ($this->option('undelivered')) {
            $query['delivery_success'] = 'false';
        }

        $events = [];

        do {
            $response = Http::withToken($key)->acceptJson()
                ->get(rtrim((string) config('stripe-event-guard.api_base'), '/').'/v1/events', $query);

            if ($response->failed()) {
                $this->error('Stripe returned HTTP '.$response->status().': '.($response->json('error.message') ?? 'no message'));

                return null;
            }

            // Decode as objects so empty JSON objects stay {} when the event is sent again.
            $page = json_decode($response->body());

            foreach ($page->data as $event) {
                $events[] = $event;
            }

            $query['starting_after'] = end($page->data)->id ?? null;
        } while (($page->has_more ?? false) && $query['starting_after']);

        // Stripe lists newest first. Replay oldest first, keeping Stripe's order for events in the same second.
        $events = array_reverse($events);
        usort($events, fn ($a, $b) => $a->created <=> $b->created);

        return $events;
    }

    private function parseSince(string $value): ?int
    {
        if (! preg_match('/^(\d+)([mhd])$/', trim($value), $m)) {
            return null;
        }

        return (int) $m[1] * ['m' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
    }
}

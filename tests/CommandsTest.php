<?php

namespace Hanzalah\StripeEventGuard\Tests;

use Hanzalah\StripeEventGuard\Tests\Fixtures\RecordingHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class CommandsTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    private function page(array $events, bool $hasMore): array
    {
        return ['object' => 'list', 'data' => $events, 'has_more' => $hasMore, 'url' => '/v1/events'];
    }

    public function test_replays_only_missed_events_oldest_first(): void
    {
        $handled = $this->event(['id' => 'evt_handled', 'created' => time() - 300]);
        $this->deliver($handled)->assertOk();
        RecordingHandler::$calls = [];

        // Stripe lists newest first, across two pages.
        $e3 = $this->event(['id' => 'evt_3', 'created' => time() - 100, 'data' => ['object' => ['metadata' => (object) []]]]);
        $e2 = $this->event(['id' => 'evt_2', 'created' => time() - 200]);
        $e1 = $this->event(['id' => 'evt_1', 'created' => time() - 400]);

        Http::fake(['api.stripe.com/v1/events*' => Http::sequence()
            ->push($this->page([$e3, $e2], true))
            ->push($this->page([$handled, $e1], false)),
        ]);

        $code = Artisan::call('stripe-guard:replay', ['--since' => '2h']);
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Found 4 events, 1 already handled, 3 missed.', $output);
        $this->assertStringContainsString('Done. 3 replayed, 0 failed.', $output);

        $this->assertSame(['evt_1', 'evt_2', 'evt_3'], RecordingHandler::$calls);
        $this->assertSame('replay', $this->row('evt_2')->source);

        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'starting_after=evt_2'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk_test_123'));
    }

    public function test_running_again_replays_nothing(): void
    {
        $e1 = $this->event(['id' => 'evt_a', 'created' => time() - 60]);
        Http::fake(['api.stripe.com/v1/events*' => Http::response($this->page([$e1], false))]);

        $this->artisan('stripe-guard:replay')->assertSuccessful();
        $this->artisan('stripe-guard:replay')->expectsOutputToContain('0 missed')->assertSuccessful();

        $this->assertSame(['evt_a'], RecordingHandler::$calls);
    }

    public function test_dry_run_and_filters(): void
    {
        Http::fake(['api.stripe.com/v1/events*' => Http::response($this->page([$this->event(['id' => 'evt_x', 'created' => time() - 60])], false))]);

        $this->artisan('stripe-guard:replay', ['--dry-run' => true, '--undelivered' => true, '--type' => ['invoice.paid', 'invoice.payment_failed'], '--since' => '3d'])
            ->expectsOutputToContain('evt_x')
            ->assertSuccessful();

        $this->assertSame([], RecordingHandler::$calls);
        Http::assertSent(function (Request $r) {
            $url = urldecode($r->url());

            return str_contains($url, 'delivery_success=false')
                && str_contains($url, 'types[0]=invoice.paid')
                && str_contains($url, 'types[1]=invoice.payment_failed')
                && str_contains($url, 'created[gte]=');
        });
    }

    public function test_stripe_error_is_reported(): void
    {
        Http::fake(['api.stripe.com/v1/events*' => Http::response(['error' => ['message' => 'Invalid API Key provided']], 401)]);

        $this->artisan('stripe-guard:replay')->expectsOutputToContain('Invalid API Key provided')->assertFailed();
    }

    public function test_bad_since_value(): void
    {
        $this->artisan('stripe-guard:replay', ['--since' => 'yesterday'])->assertFailed();
    }

    public function test_prune_keeps_failed_and_recent_events(): void
    {
        $db = $this->app['db']->table('stripe_guard_events');
        $old = now()->subDays(120);
        $db->insert([
            ['id' => 'evt_old', 'type' => 't', 'event_created' => 1, 'status' => 'processed', 'processed_at' => $old, 'created_at' => $old, 'updated_at' => $old],
            ['id' => 'evt_new', 'type' => 't', 'event_created' => 1, 'status' => 'processed', 'processed_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'evt_failed', 'type' => 't', 'event_created' => 1, 'status' => 'failed', 'processed_at' => null, 'created_at' => $old, 'updated_at' => $old],
        ]);

        $this->artisan('stripe-guard:prune', ['--days' => 90])->expectsOutputToContain('Deleted 1')->assertSuccessful();

        $this->assertSame(['evt_failed', 'evt_new'], $this->app['db']->table('stripe_guard_events')->orderBy('id')->pluck('id')->all());
    }
}

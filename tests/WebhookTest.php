<?php

namespace Hanzalah\StripeEventGuard\Tests;

use Hanzalah\StripeEventGuard\Events\EventProcessed;
use Hanzalah\StripeEventGuard\Events\EventSkipped;
use Hanzalah\StripeEventGuard\Tests\Fixtures\FlakyHandler;
use Hanzalah\StripeEventGuard\Tests\Fixtures\RecordingHandler;
use Illuminate\Support\Facades\Event;

class WebhookTest extends TestCase
{
    public function test_event_is_processed_once(): void
    {
        $event = $this->event();

        $this->deliver($event)->assertOk()->assertJson(['status' => 'processed', 'handlers' => 1]);
        $this->deliver($event)->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertSame([$event['id']], RecordingHandler::$calls);
        $this->assertSame('processed', $this->row($event['id'])->status);
        $this->assertSame(1, (int) $this->row($event['id'])->attempts);
    }

    public function test_bad_signature_is_rejected_and_not_recorded(): void
    {
        $event = $this->event();

        $this->deliver($event, secret: 'whsec_wrong')->assertStatus(400);

        $this->assertNull($this->row($event['id']));
        $this->assertSame([], RecordingHandler::$calls);
    }

    public function test_old_signature_is_rejected(): void
    {
        $this->deliver($this->event(), timestamp: time() - 600)->assertStatus(400);
    }

    public function test_failed_handler_rolls_back_so_the_retry_runs(): void
    {
        FlakyHandler::$failuresLeft = 1;
        $event = $this->event(['type' => 'invoice.payment_failed']);

        $this->deliver($event)->assertStatus(500);

        $row = $this->row($event['id']);
        $this->assertSame('failed', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertStringContainsString('deadlock', $row->last_error);
        // The handler's own write was rolled back with the claim.
        $this->assertSame(0, $this->app['db']->table('stripe_guard_objects')->where('object_id', 'side_effect_'.$event['id'])->count());

        // Stripe retries. This time it works.
        $this->deliver($event)->assertOk()->assertJson(['status' => 'processed']);

        $row = $this->row($event['id']);
        $this->assertSame('processed', $row->status);
        $this->assertSame(2, (int) $row->attempts);
        $this->assertNull($row->last_error);
        $this->assertSame(1, $this->app['db']->table('stripe_guard_objects')->where('object_id', 'side_effect_'.$event['id'])->count());
    }

    public function test_middleware_in_front_of_another_controller(): void
    {
        $event = $this->event();

        $this->deliver($event, '/other/webhook', headers: ['X-Fail' => '1'])->assertStatus(500);
        $this->assertSame('failed', $this->row($event['id'])->status);
        $this->assertStringContainsString('HTTP 500', $this->row($event['id'])->last_error);

        $this->deliver($event, '/other/webhook')->assertOk()->assertSee('ok');
        $this->deliver($event, '/other/webhook')->assertOk()->assertJson(['status' => 'duplicate']);

        $this->assertCount(2, RecordingHandler::$calls);
    }

    public function test_older_subscription_event_is_skipped(): void
    {
        $newer = $this->event(['type' => 'customer.subscription.updated', 'created' => 1_800_000_200, 'data' => ['object' => ['id' => 'sub_1']]]);
        $older = $this->event(['type' => 'customer.subscription.updated', 'created' => 1_800_000_100, 'data' => ['object' => ['id' => 'sub_1']]]);
        $sameSecond = $this->event(['type' => 'customer.subscription.deleted', 'created' => 1_800_000_200, 'data' => ['object' => ['id' => 'sub_1']]]);

        $this->deliver($newer)->assertJson(['status' => 'processed']);
        $this->deliver($older)->assertOk()->assertJson(['status' => 'stale']);
        $this->deliver($sameSecond)->assertJson(['status' => 'processed']);

        $this->assertSame([$newer['id'], $sameSecond['id']], RecordingHandler::$calls);
        $this->assertSame('skipped', $this->row($older['id'])->status);
        $this->assertStringContainsString($newer['id'], $this->row($older['id'])->last_error);

        // A stale event that comes again is still a duplicate, not reprocessed.
        $this->deliver($older)->assertJson(['status' => 'duplicate']);
    }

    public function test_types_outside_the_ordered_list_are_never_skipped(): void
    {
        $this->deliver($this->event(['created' => 1_800_000_200]))->assertJson(['status' => 'processed']);
        $this->deliver($this->event(['created' => 1_800_000_100]))->assertJson(['status' => 'processed']);

        $this->assertCount(2, RecordingHandler::$calls);
    }

    public function test_ordering_can_be_turned_off(): void
    {
        config(['stripe-event-guard.ordered_events' => []]);
        $base = ['type' => 'customer.subscription.updated', 'data' => ['object' => ['id' => 'sub_2']]];

        $this->deliver($this->event($base + ['created' => 1_800_000_200]))->assertJson(['status' => 'processed']);
        $this->deliver($this->event($base + ['created' => 1_800_000_100]))->assertJson(['status' => 'processed']);
    }

    public function test_rolled_secrets_are_both_accepted(): void
    {
        config(['stripe-event-guard.secrets' => ['whsec_new', self::SECRET]]);

        $this->deliver($this->event(), secret: 'whsec_new')->assertOk();
        $this->deliver($this->event())->assertOk();
    }

    public function test_events_are_dispatched(): void
    {
        Event::fake([EventProcessed::class, EventSkipped::class]);
        $event = $this->event();

        $this->deliver($event);
        $this->deliver($event);

        Event::assertDispatched(EventProcessed::class, fn ($e) => $e->event['id'] === $event['id'] && $e->source === 'webhook');
        Event::assertDispatched(EventSkipped::class, fn ($e) => $e->reason === 'duplicate');
    }

    public function test_not_an_event_is_rejected(): void
    {
        $this->deliver(['hello' => 'world'])->assertStatus(400);
    }

    public function test_missing_secret_config_fails_loudly(): void
    {
        config(['stripe-event-guard.secrets' => []]);

        $this->deliver($this->event())->assertStatus(500);
    }
}

<?php

namespace Hanzalah\StripeEventGuard\Tests;

use Hanzalah\StripeEventGuard\Signature;
use Hanzalah\StripeEventGuard\StripeEventGuardServiceProvider;
use Hanzalah\StripeEventGuard\Tests\Fixtures\FlakyHandler;
use Hanzalah\StripeEventGuard\Tests\Fixtures\RecordingHandler;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use DatabaseMigrations;

    protected const SECRET = 'whsec_test_secret_one';

    protected function setUp(): void
    {
        parent::setUp();
        RecordingHandler::$calls = [];
        FlakyHandler::$failuresLeft = 0;
    }

    protected function getPackageProviders($app): array
    {
        return [StripeEventGuardServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('stripe-event-guard.secrets', [self::SECRET]);
        $app['config']->set('stripe-event-guard.api_key', 'sk_test_123');
        $app['config']->set('stripe-event-guard.handlers', [
            '*' => RecordingHandler::class,
            'invoice.payment_failed' => FlakyHandler::class,
        ]);
    }

    protected function defineRoutes($router): void
    {
        Route::guardedStripeWebhooks('stripe/webhook');

        // Stands in for Cashier or any other controller behind the middleware.
        Route::post('other/webhook', function () {
            RecordingHandler::$calls[] = json_decode(request()->getContent(), true)['id'];

            return request()->header('X-Fail') ? response('broken', 500) : response('ok');
        })->middleware('stripe.guard');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function event(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'evt_'.uniqid(),
            'object' => 'event',
            'type' => 'invoice.paid',
            'created' => 1_800_000_000,
            'livemode' => false,
            'data' => ['object' => ['id' => 'in_123', 'object' => 'invoice']],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, string>  $headers
     */
    protected function deliver(array $event, string $uri = '/stripe/webhook', ?string $secret = null, ?int $timestamp = null, array $headers = []): TestResponse
    {
        $body = json_encode($event, JSON_PRETTY_PRINT);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => Signature::sign($body, $secret ?? self::SECRET, $timestamp)];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], $server, $body);
    }

    protected function row(string $id): ?object
    {
        return $this->app['db']->table('stripe_guard_events')->where('id', $id)->first();
    }
}

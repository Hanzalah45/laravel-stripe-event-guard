<?php

namespace Hanzalah\StripeEventGuard;

use Hanzalah\StripeEventGuard\Console\PruneCommand;
use Hanzalah\StripeEventGuard\Console\ReplayCommand;
use Hanzalah\StripeEventGuard\Http\Controllers\WebhookController;
use Hanzalah\StripeEventGuard\Http\Middleware\GuardStripeEvent;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class StripeEventGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/stripe-event-guard.php', 'stripe-event-guard');
        $this->app->singleton(Ledger::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('stripe.guard', GuardStripeEvent::class);

        Route::macro('guardedStripeWebhooks', function (string $uri = 'stripe/webhook') {
            return Route::post($uri, WebhookController::class)
                ->middleware('stripe.guard')
                ->withoutMiddleware('Illuminate\Foundation\Http\Middleware\ValidateCsrfToken')
                ->name('stripe-event-guard.webhook');
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/stripe-event-guard.php' => config_path('stripe-event-guard.php')], 'stripe-event-guard-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'stripe-event-guard-migrations');
            $this->commands([ReplayCommand::class, PruneCommand::class]);
        }
    }
}

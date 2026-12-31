<?php

namespace WebhookGuard;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Registers config, the facade backing service and the publish tags
 * `webhook-guard-config` / `webhook-guard-migrations` (contract §1, §6, §8).
 */
final class WebhookGuardServiceProvider extends ServiceProvider
{
    /** Merge package config, bind the registrar and ensure the log channel exists. */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhook-guard.php', 'webhook-guard');

        $this->registerWebhookGuardLogChannel();

        $this->app->singleton('webhook-guard', static function (Application $app): WebhookGuardRegistrar {
            return new WebhookGuardRegistrar($app->make(Router::class));
        });
    }

    /** Register the publishable config and migration files. */
    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/webhook-guard.php' => config_path('webhook-guard.php'),
        ], 'webhook-guard-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'webhook-guard-migrations');
    }

    /**
     * Contract §9 logs failures on the `webhook-guard` channel. The channel is
     * registered here when the host app does not define one, so the channel is
     * always resolvable; an app may override it in its own logging config.
     */
    private function registerWebhookGuardLogChannel(): void
    {
        $config = $this->app->make(Repository::class);

        if ($config->get('logging.channels.webhook-guard') !== null) {
            return;
        }

        $config->set('logging.channels.webhook-guard', [
            'driver' => 'daily',
            'days' => 14,
            'path' => storage_path('logs/webhook-guard.log'),
            'level' => 'debug',
        ]);
    }
}

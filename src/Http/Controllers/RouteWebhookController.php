<?php

namespace WebhookGuard\Http\Controllers;

use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Concrete controller behind WebhookGuard::route() (contract §6). The
 * registrar pins provider and handler as route defaults (route:cache-safe,
 * closure-free), which surface as route parameters at dispatch time.
 * Registration goes through WebhookGuardRegistrar only — missing defaults
 * throw rather than guess.
 */
final class RouteWebhookController extends WebhookGuardController
{
    /** Route default carrying the provider name. */
    public const PROVIDER_KEY = 'webhook-guard-provider';

    /** Route default carrying the handler class-string. */
    public const HANDLER_KEY = 'webhook-guard-handler';

    protected function provider(): string
    {
        return $this->routeDefault(self::PROVIDER_KEY, 'provider');
    }

    protected function handler(): string
    {
        return $this->routeDefault(self::HANDLER_KEY, 'handler class-string');
    }

    private function routeDefault(string $key, string $label): string
    {
        $value = Route::current()?->parameter($key);

        if (! is_string($value) || $value === '') {
            throw new RuntimeException(sprintf(
                'WebhookGuard: route default %s (%s) missing — register guarded routes via WebhookGuardRegistrar only.',
                $key,
                $label,
            ));
        }

        return $value;
    }
}

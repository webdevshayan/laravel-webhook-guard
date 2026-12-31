<?php

namespace WebhookGuard\Facades;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;
use WebhookGuard\WebhookGuardRegistrar;

/**
 * Contract §6 entry point:
 * `WebhookGuard::route('/webhooks/stripe', StripeSigner::class, ProcessStripeEvent::class)`.
 *
 * @method static Route route(string $path, string $signer, string $job)
 *
 * @see WebhookGuardRegistrar
 */
final class WebhookGuard extends Facade
{
    /** Facade accessor (contract §6). */
    protected static function getFacadeAccessor(): string
    {
        return 'webhook-guard';
    }
}

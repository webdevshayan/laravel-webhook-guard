<?php

namespace WebhookGuard\Tests\Support;

use WebhookGuard\Http\Controllers\WebhookGuardController;

/**
 * Concrete controller an adopting app writes: one provider, one handler
 * (contract §5 abstract methods).
 */
final class TestWebhookController extends WebhookGuardController
{
    protected function provider(): string
    {
        return 'stripe';
    }

    protected function handler(): string
    {
        return TestHandler::class;
    }
}

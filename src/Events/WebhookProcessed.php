<?php

namespace WebhookGuard\Events;

/**
 * Fired by the ProcessWebhook wrapper when the user handler returned without
 * throwing — after `status = processed` and `processed_at = now` (contract §10).
 */
final class WebhookProcessed
{
    /** Provider, event id and type of the delivery whose handler succeeded. */
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
    ) {}
}

<?php

namespace WebhookGuard\Events;

/**
 * Fired for every verified request, including duplicates (contract §10).
 * Rejections never fire it.
 */
final class WebhookReceived
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly array $payload,
    ) {}
}

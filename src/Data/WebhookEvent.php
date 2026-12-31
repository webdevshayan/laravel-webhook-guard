<?php

namespace WebhookGuard\Data;

/**
 * DTO passed to the user handler (contract §9):
 * `public function handle(WebhookEvent $event): void`.
 */
final class WebhookEvent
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

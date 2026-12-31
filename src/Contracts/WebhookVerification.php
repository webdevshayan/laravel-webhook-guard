<?php

namespace WebhookGuard\Contracts;

/**
 * Immutable verification result passed from the middleware to the controller
 * via the `webhook-guard.verification` request attribute (contract §4).
 * `eventId`/`eventType`/`payload` are populated only for `Valid` results.
 */
final class WebhookVerification
{
    /**
     * @param  array<string, mixed>|null  $payload  Full decoded envelope.
     */
    public function __construct(
        public readonly VerificationStatus $status,
        public readonly ?string $eventId = null,
        public readonly ?string $eventType = null,
        public readonly ?array $payload = null,
    ) {}
}

<?php

namespace WebhookGuard\Events;

/**
 * Fired on any 401/400 reject path (contract §10). `reason` is one of
 * missing_signature_header, invalid_signature, stale_timestamp,
 * malformed_json. The 503 missing-secret path never fires this event —
 * it logs instead (contract §7).
 */
final class WebhookRejected
{
    /** Provider, the §7 reason code and the HTTP status it maps to. */
    public function __construct(
        public readonly string $provider,
        public readonly string $reason,
        public readonly int $statusCode,
    ) {}
}

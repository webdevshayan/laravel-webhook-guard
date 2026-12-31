<?php

namespace WebhookGuard\Contracts;

/**
 * Provider-specific signature verification. Implementations MUST be pure:
 * framework-free inputs in (raw body, headers, secret, tolerance), a
 * {@see WebhookVerification} out — no Request or container dependency.
 *
 * Rules (contract §2):
 * - the signature comparison MUST be `hash_equals` (constant time);
 * - the signature MUST be compared BEFORE the timestamp tolerance is evaluated,
 *   so a tampered request cannot learn whether its timestamp is stale;
 * - `VerificationStatus::Valid` MUST only be returned when the envelope yields
 *   a parseable `eventId`, otherwise `VerificationStatus::MalformedBody`.
 */
interface Signer
{
    /**
     * Verify a signed webhook delivery.
     *
     * @param  string  $rawBody  Raw, unmodified request body (signature input).
     * @param  array<string, string>  $headers  Lowercase header name => first value.
     * @param  string  $secret  providers.<name>.secret.
     * @param  int  $tolerance  config('webhook-guard.tolerance').
     */
    public function verify(string $rawBody, array $headers, string $secret, int $tolerance): WebhookVerification;
}

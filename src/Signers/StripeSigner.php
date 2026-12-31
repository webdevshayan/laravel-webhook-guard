<?php

namespace WebhookGuard\Signers;

use WebhookGuard\Contracts\Signer;
use WebhookGuard\Contracts\VerificationStatus;
use WebhookGuard\Contracts\WebhookVerification;

/**
 * Stripe scheme (contract §3): `Stripe-Signature: t=<epoch>,v1=<hex>` —
 * HMAC-SHA256 over "{t}.{rawBody}". The ONLY signature comparison is a single
 * `hash_equals` call, performed before the tolerance check; multiple `v1`
 * values (key rotation) all route through that one call site.
 */
final class StripeSigner implements Signer
{
    private const SIGNATURE_HEADER = 'stripe-signature';

    /**
     * Stripe verification (contract §2): missing header → MissingHeader,
     * unparsable header or failed compare → InvalidSignature, stale →
     * StaleTimestamp, otherwise the envelope must yield a non-empty string
     * event id or MalformedBody. The signature compare runs before the
     * tolerance check; the only compare is the single `hash_equals` seam.
     *
     * @param  array<string, string>  $headers  Lowercase header name => first value.
     */
    public function verify(string $rawBody, array $headers, string $secret, int $tolerance): WebhookVerification
    {
        $header = $headers[self::SIGNATURE_HEADER] ?? null;

        if (! is_string($header) || $header === '') {
            return new WebhookVerification(VerificationStatus::MissingHeader);
        }

        $parsed = $this->parseHeader($header);

        if ($parsed === null) {
            return new WebhookVerification(VerificationStatus::InvalidSignature);
        }

        if (! $this->signatureMatches(hash_hmac('sha256', $parsed['timestamp'].'.'.$rawBody, $secret), $parsed['signatures'])) {
            return new WebhookVerification(VerificationStatus::InvalidSignature);
        }

        if (abs(time() - $parsed['timestamp']) > $tolerance) {
            return new WebhookVerification(VerificationStatus::StaleTimestamp);
        }

        return $this->parseEnvelope($rawBody);
    }

    /**
     * Split `t=<epoch>,v1=<hex>[,v1=<hex>…]`; unknown schemes (v0, future
     * prefixes) are ignored, anything unparsable yields null.
     *
     * @return array{timestamp: int, signatures: list<string>}|null
     */
    private function parseHeader(string $header): ?array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $segment) {
            $pair = explode('=', $segment, 2);

            if (count($pair) !== 2) {
                return null;
            }

            [$key, $value] = [trim($pair[0]), trim($pair[1])];

            if ($key === 't') {
                if (! ctype_digit($value)) {
                    return null;
                }
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return null;
        }

        return ['timestamp' => $timestamp, 'signatures' => $signatures];
    }

    /**
     * Single constant-time seam (TESTING.md C4): every candidate signature is
     * compared through this one `hash_equals` call — length-safe, no
     * userland early-exit.
     *
     * @param  list<string>  $signatures
     */
    private function signatureMatches(string $expected, array $signatures): bool
    {
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** JSON parse + event id extraction run only AFTER signature and tolerance. */
    private function parseEnvelope(string $rawBody): WebhookVerification
    {
        $payload = $this->envelopePayload($rawBody);

        if ($payload === null) {
            return new WebhookVerification(VerificationStatus::MalformedBody);
        }

        $eventId = $payload['id'] ?? null;

        if (! is_string($eventId) || $eventId === '') {
            return new WebhookVerification(VerificationStatus::MalformedBody);
        }

        $eventType = $payload['type'] ?? null;

        return new WebhookVerification(
            VerificationStatus::Valid,
            $eventId,
            is_string($eventType) ? $eventType : null,
            $payload,
        );
    }

    /**
     * Decoded envelope with provable string keys — json_decode(..., true)
     * always yields string keys at runtime, but the rebuild makes it
     * statically provable so the payload satisfies the
     * `array<string, mixed>` contract shape through the whole pipeline.
     * Null when the body is not a JSON object/array.
     *
     * @return array<string, mixed>|null
     */
    private function envelopePayload(string $rawBody): ?array
    {
        $decoded = json_decode($rawBody, true);

        if (! is_array($decoded)) {
            return null;
        }

        $payload = [];

        foreach ($decoded as $key => $value) {
            $payload[(string) $key] = $value;
        }

        return $payload;
    }
}

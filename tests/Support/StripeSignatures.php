<?php

namespace WebhookGuard\Tests\Support;

/**
 * Deterministic Stripe-style fixtures: computes `t=…,v1=…` headers the same
 * way Stripe does — HMAC-SHA256 over "{timestamp}.{rawBody}".
 */
final class StripeSignatures
{
    public const SECRET = 'whsec_51HfixtureSecretForTestsOnly';

    public const EVENT_ID = 'evt_1Nabcdefghijklmnopqrstuvwxyz012345';

    public const EVENT_TYPE = 'invoice.payment_succeeded';

    /** Full decoded envelope (contract §8 payload). */
    public static function payload(): array
    {
        return [
            'id' => self::EVENT_ID,
            'type' => self::EVENT_TYPE,
            'data' => ['object' => ['amount' => 4242, 'currency' => 'usd']],
        ];
    }

    /** Raw body bytes matching payload(). */
    public static function body(): string
    {
        $encoded = json_encode(self::payload());

        return is_string($encoded) ? $encoded : '{}';
    }

    /**
     * Valid signature header over the given body bytes.
     *
     * @param  ?int  $timestamp  fixed epoch seconds (defaults to now)
     */
    public static function header(string $body, string $secret = self::SECRET, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$body, $secret));
    }
}

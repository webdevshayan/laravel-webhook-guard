<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Events\WebhookRejected;
use WebhookGuard\Tests\Support\StripeSignatures;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

/**
 * SECURITY REVIEW (a) — log injection. An unauthenticated attacker crafts a
 * `Stripe-Signature` header whose value carries newlines and control
 * characters, trying to forge additional log lines on the `webhook-guard`
 * channel. Required outcome: the request is rejected (401) before any write,
 * no exception escapes, and the rejection log record contains zero attacker
 * bytes — the message is built solely from config-side provider/signer
 * strings and the reason code; the context array is JSON-encoded by Laravel.
 */
test('log_injection_via_signature_header_is_rejected_and_the_log_record_stays_clean', function () {
    $channel = $this->spyWebhookGuardLogChannel();

    $body = StripeSignatures::body();
    $header = 't='.time().",v1=deadbeef\n[2026-12-31 17:00:00] production.ERROR: FORGED LOG LINE\r\n\x01\x02\x1b injected\x00";

    $response = $this->postSigned('/webhooks/stripe', $body, $header);

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, fn (WebhookRejected $event) => $event->reason === 'invalid_signature' && $event->statusCode === 401);
    Event::assertNotDispatched(WebhookReceived::class);

    $channel->shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, 'SIGNATURE_REJECTED')
            && ! str_contains($message, 'FORGED')
            && ! str_contains($message, 'injected')
            && ! str_contains($message, "\n")
            && ! str_contains($message, "\r")
            && $context === ['provider' => 'stripe', 'reason' => 'invalid_signature'],
    );
});

/**
 * SECURITY REVIEW (a, control-character variant) — a header consisting of
 * bare control characters parses to nothing usable; the signer must answer
 * `InvalidSignature` (not MissingHeader, not an exception) and write nothing.
 */
test('signature_header_of_pure_control_characters_is_rejected_without_a_write', function () {
    $body = StripeSignatures::body();
    $header = "\r\n\x00\x1b\t";

    $response = $this->postSigned('/webhooks/stripe', $body, $header);

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);
    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
});

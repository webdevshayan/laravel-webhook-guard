<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Events\WebhookRejected;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Tests\Support\StripeSignatures;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

// TESTING.md row 6 — signed but outside the tolerance window: 400 with the
// stale_timestamp reason, rejected before any DB write or dispatch.
test('stale_timestamp_is_rejected', function () {
    $body = StripeSignatures::body();
    $stale = StripeSignatures::header($body, timestamp: time() - 301);

    $response = $this->postSigned('/webhooks/stripe', $body, $stale);

    $response->assertStatus(400);
    $response->assertExactJson(['error' => ['code' => 'stale_timestamp']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, function (WebhookRejected $event) {
        return $event->reason === 'stale_timestamp' && $event->statusCode === 400;
    });
    Event::assertNotDispatched(WebhookReceived::class);
});

// TESTING.md M4 gate — the window is fully config-driven: shrinking tolerance
// to 10 flips the outcome for a 300s-old timestamp that was previously valid.
test('config_override_tolerance_flips_the_outcome', function () {
    $body = StripeSignatures::body();
    $aged = StripeSignatures::header($body, timestamp: time() - 300);

    $this->configureWebhookGuard(['tolerance' => 300]);
    $this->postSigned('/webhooks/stripe', $body, $aged)->assertStatus(202);

    Queue::assertPushed(ProcessWebhook::class, 1);

    $this->configureWebhookGuard(['tolerance' => 10]);
    $this->postSigned('/webhooks/stripe', $body, $aged)
        ->assertStatus(400)
        ->assertExactJson(['error' => ['code' => 'stale_timestamp']]);
    $this->assertDatabaseCount('webhook_events', 1); // the first (valid) request only
});

// TESTING.md M4 gate — future timestamps beyond the window are stale too
// (abs-diff semantics mirror the Stripe SDK).
test('future_timestamp_beyond_tolerance_is_stale', function () {
    $body = StripeSignatures::body();
    $ahead = StripeSignatures::header($body, timestamp: time() + 301);

    $this->postSigned('/webhooks/stripe', $body, $ahead)
        ->assertExactJson(['error' => ['code' => 'stale_timestamp']]);
    $this->assertDatabaseCount('webhook_events', 0);
});

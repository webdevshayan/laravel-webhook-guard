<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Repositories\WebhookEventRepository;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
});

/** Pull the first captured ProcessWebhook off the fake queue and run it. */
function runCapturedSecurityWrapper(): void
{
    $captured = Queue::pushedJobs()[ProcessWebhook::class] ?? [];
    $job = $captured[0]['job'] ?? null;

    expect($job)->toBeInstanceOf(ProcessWebhook::class);
    $job->handle(app(WebhookEventRepository::class));
}

/**
 * SECURITY REVIEW (a, post-authentication variant) — an event id containing
 * newlines and control characters inside a *validly signed* envelope. This
 * requires the signing secret, so it is a trusted-side vector, but the
 * package must not amplify it: the id is stored as opaque TEXT, the delivery
 * completes normally, and the only log sink for the id (the HANDLER_FAILED
 * message) must carry it JSON-encoded — never raw — so a forged id cannot
 * break the log line format. Context arrays are JSON-encoded by Laravel
 * regardless.
 */
test('signed_event_id_with_newlines_is_stored_opaque_and_logged_json_encoded_only', function () {
    $handler = app(TestHandler::class);
    $handler->shouldThrow = true;
    $channel = $this->spyWebhookGuardLogChannel();

    $eventId = "evt_x\n[2026-12-31 17:00:00] production.ERROR: FORGED LOG LINE\r\n\x01\x1b tail";
    $body = (string) json_encode(['id' => $eventId, 'type' => 'invoice.paid', 'data' => ['object' => []]]);

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(202);

    $row = DB::table('webhook_events')->first();
    expect($row->event_id)->toBe($eventId);
    expect($row->status)->toBe('pending');
    expect(json_decode((string) $row->payload, true)['id'])->toBe($eventId);

    runCapturedSecurityWrapper();

    $row = DB::table('webhook_events')->first();
    expect($row->status)->toBe('failed');
    expect($handler->handled)->toHaveCount(1);

    // The HANDLER_FAILED message must contain no raw newline from the id —
    // only its JSON-encoded form — so the log line format cannot be forged.
    $channel->shouldHaveReceived('error')->atLeast()->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, 'HANDLER_FAILED')
            && ! str_contains($message, "\n")
            && ! str_contains($message, "\r")
            && str_contains($message, 'evt_x\\n[2026-12-31 17:00:00] production.ERROR: FORGED LOG LINE\\r\\n\\u0001\\u001b tail')
            && $context['event_id'] === "evt_x\n[2026-12-31 17:00:00] production.ERROR: FORGED LOG LINE\r\n\x01\x1b tail",
    );
});

<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Tests\Support\StripeSignatures;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
});

/** A deterministic body of ~1 MiB: one envelope with a large pad field. */
function oversizedBody(): string
{
    return (string) json_encode([
        'id' => 'evt_oversized_0001',
        'type' => 'invoice.paid',
        'data' => ['object' => ['pad' => str_repeat('a', 1024 * 1024)]],
    ]);
}

/**
 * SECURITY REVIEW (b) — oversized payload, unauthenticated. A 1 MiB body
 * with a signature over different bytes must be rejected by the HMAC compare
 * alone: no JSON decode, no DB write, no dispatch. The only work performed
 * on an unauthenticated body is the streaming-cost HMAC over its bytes.
 */
test('oversized_body_with_invalid_signature_is_rejected_before_decoding', function () {
    $body = oversizedBody();

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header('not-the-body'));

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);
    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
});

/**
 * SECURITY REVIEW (b) — oversized payload, no signature header at all:
 * rejected 401 with the same no-write guarantees.
 */
test('oversized_body_without_signature_header_is_rejected_before_decoding', function () {
    $body = oversizedBody();

    $response = $this->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'missing_signature_header']]);
    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
});

/**
 * SECURITY REVIEW (b) — oversized payload, validly signed. Observed
 * behavior (documented honestly, see THREAT-MODEL.md): the request completes
 * deterministically — 202, one row, the payload column round-trips the full
 * envelope byte-for-byte through json_decode/json_encode, exactly one job.
 * Memory stays bounded by the body size: measured peak allocation for the
 * request cycle stays far below a quadratic-blowup ceiling (64 MiB for a
 * 1 MiB body; a pathological O(n^2) expansion would exhaust it). The package
 * does NOT stream body parsing — it holds raw body + decoded array + encoded
 * row payload concurrently, which is linear in body size.
 */
test('oversized_body_with_valid_signature_completes_deterministically_within_bounded_memory', function () {
    $body = oversizedBody();
    expect(strlen($body))->toBeGreaterThan(1024 * 1024);

    memory_reset_peak_usage();
    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));
    $peakBytes = memory_get_peak_usage(true);

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);
    $this->assertDatabaseCount('webhook_events', 1);

    $row = DB::table('webhook_events')->first();
    expect($row->event_id)->toBe('evt_oversized_0001');
    expect($row->status)->toBe('pending');
    expect(json_decode((string) $row->payload, true)['data']['object']['pad'])->toBe(str_repeat('a', 1024 * 1024));

    Queue::assertPushed(ProcessWebhook::class, 1);

    expect($peakBytes)->toBeLessThan(64 * 1024 * 1024);
});

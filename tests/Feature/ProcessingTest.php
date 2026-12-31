<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Events\WebhookProcessed;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Repositories\WebhookEventRepository;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

/** Pull the first captured ProcessWebhook off the fake queue and run it. */
function runCapturedWrapper(): void
{
    $captured = Queue::pushedJobs()[ProcessWebhook::class] ?? [];
    $job = $captured[0]['job'] ?? null;

    expect($job)->toBeInstanceOf(ProcessWebhook::class);
    $job->handle(app(WebhookEventRepository::class));
}

// TESTING.md row 5 — replay: identical redelivery acks 200 duplicate, no
// second push; the wrapper runs exactly once, so WebhookProcessed once and
// processed_at is set only after handler success.
test('replayed_event_is_processed_once', function () {
    $body = StripeSignatures::body();
    $header = StripeSignatures::header($body);

    $this->postSigned('/webhooks/stripe', $body, $header)->assertStatus(202);
    $this->postSigned('/webhooks/stripe', $body, $header)
        ->assertStatus(200)
        ->assertExactJson(['status' => 'duplicate']);

    Queue::assertPushed(ProcessWebhook::class, 1);
    $this->assertDatabaseCount('webhook_events', 1);

    runCapturedWrapper();

    Event::assertDispatchedTimes(WebhookProcessed::class, 1);
    Event::assertDispatched(WebhookProcessed::class, fn (WebhookProcessed $event) => $event->eventId === StripeSignatures::EVENT_ID);

    $row = DB::table('webhook_events')->first();
    expect($row->status)->toBe('processed');
    expect($row->processed_at)->not->toBeNull();
});

// TESTING.md row 9 — handler throws: the wrapper returns normally (queue sees
// success, no retry storm), row failed + exception set + processed_at null,
// error logged on the `webhook-guard` channel; redelivery acks 200 without a
// second push.
test('handler_exception_is_caught_logged_and_not_retried', function () {
    $handler = app(TestHandler::class);
    $handler->shouldThrow = true;
    $channel = $this->spyWebhookGuardLogChannel();

    $body = StripeSignatures::body();
    $header = StripeSignatures::header($body);

    $this->postSigned('/webhooks/stripe', $body, $header)->assertStatus(202);
    runCapturedWrapper();

    $row = DB::table('webhook_events')->first();

    expect($row->status)->toBe('failed');
    expect($row->exception)->toBe('test handler exploded');
    expect($row->processed_at)->toBeNull();
    expect($handler->handled)->toHaveCount(1);

    $channel->shouldHaveReceived('error')->atLeast()->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, 'HANDLER_FAILED') && str_contains($message, 'test handler exploded'),
    );

    // redelivery of the same event id: acked 200, no reprocessing, no second push
    $this->postSigned('/webhooks/stripe', $body, $header)
        ->assertStatus(200)
        ->assertExactJson(['status' => 'duplicate']);
    Queue::assertPushed(ProcessWebhook::class, 1);
});

// TESTING.md row 12 — unknown event types are recorded and dispatched;
// filtering is the handler's concern (origin: stored + acked + ignored).
test('unknown_event_type_is_recorded_and_acked', function () {
    $body = '{"id":"evt_unknown_0001","type":"some.never_seen_type","data":{"object":{}}}';

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);
    $this->assertDatabaseHas('webhook_events', ['event_id' => 'evt_unknown_0001', 'status' => 'pending']);
    Queue::assertPushed(ProcessWebhook::class, 1);

    runCapturedWrapper();

    expect(app(TestHandler::class)->handled)->toBe([
        ['provider' => 'stripe', 'eventId' => 'evt_unknown_0001', 'eventType' => 'some.never_seen_type'],
    ]);
    Event::assertDispatched(WebhookProcessed::class, 1);
});

// TESTING.md row 1 wrapper side — the handler receives a properly populated
// WebhookEvent DTO (contract §9) and success flips the row to processed.
test('wrapper_hands_the_handler_a_populated_webhook_event_dto', function () {
    $body = StripeSignatures::body();
    $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body))->assertStatus(202);

    runCapturedWrapper();

    expect(app(TestHandler::class)->handled)->toBe([
        ['provider' => 'stripe', 'eventId' => StripeSignatures::EVENT_ID, 'eventType' => StripeSignatures::EVENT_TYPE],
    ]);
    Event::assertDispatched(WebhookProcessed::class, 1);

    $row = DB::table('webhook_events')->first();
    expect($row->status)->toBe('processed');
    expect($row->processed_at)->not->toBeNull();
});

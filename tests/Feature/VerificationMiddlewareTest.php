<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use WebhookGuard\Events\WebhookProcessed;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Events\WebhookRejected;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;
use WebhookGuard\Tests\Support\TestWebhookController;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

// TESTING.md row 1 — valid sig → 202 accepted, pending row, exactly one
// ProcessWebhook, WebhookReceived fired, WebhookRejected not.
test('valid_signature_dispatches_job', function () {
    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);
    $response->assertHeader('content-type', 'application/json');

    $this->assertDatabaseHas('webhook_events', [
        'provider' => 'stripe',
        'event_id' => StripeSignatures::EVENT_ID,
        'status' => 'pending',
    ]);

    Queue::assertPushed(ProcessWebhook::class, 1);
    Queue::assertPushed(ProcessWebhook::class, function (ProcessWebhook $job) {
        return $job->provider === 'stripe'
            && $job->eventId === StripeSignatures::EVENT_ID
            && $job->eventType === StripeSignatures::EVENT_TYPE
            && $job->queue === null;
    });

    Event::assertDispatched(WebhookReceived::class, function (WebhookReceived $event) {
        return $event->provider === 'stripe'
            && $event->eventId === StripeSignatures::EVENT_ID
            && $event->eventType === StripeSignatures::EVENT_TYPE
            && $event->payload === StripeSignatures::payload();
    });
    Event::assertNotDispatched(WebhookRejected::class);
});

// TESTING.md row 2 — bad sig → 401, no row, nothing pushed, WebhookRejected.
test('invalid_signature_returns_401_without_processing', function () {
    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body, secret: 'whsec_wrong'));

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, function (WebhookRejected $event) {
        return $event->provider === 'stripe' && $event->reason === 'invalid_signature' && $event->statusCode === 401;
    });
    Event::assertNotDispatched(WebhookReceived::class);
});

// TESTING.md row 3 — signature over body A must not validate body B.
test('tampered_body_is_rejected', function () {
    $body = StripeSignatures::body();
    $tampered = (string) str_replace('4242', '9999', $body);

    $response = $this->postSigned('/webhooks/stripe', $tampered, StripeSignatures::header($body));

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, fn (WebhookRejected $event) => $event->reason === 'invalid_signature');
});

// TESTING.md row 4 — signed with a different secret → reject.
test('wrong_secret_is_rejected', function () {
    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body, secret: 'whsec_attacker'));

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'invalid_signature']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
});

// TESTING.md row 7 — no signature header → 401 missing_signature_header.
test('missing_signature_header_is_rejected', function () {
    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/stripe', $body, '');

    $response->assertStatus(401);
    $response->assertExactJson(['error' => ['code' => 'missing_signature_header']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, function (WebhookRejected $event) {
        return $event->reason === 'missing_signature_header' && $event->statusCode === 401;
    });
});

// TESTING.md row 8 — valid signature over non-JSON bytes → 400 malformed_json.
test('malformed_json_returns_400', function () {
    $body = 'this is not json';

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(400);
    $response->assertExactJson(['error' => ['code' => 'malformed_json']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertDispatched(WebhookRejected::class, fn (WebhookRejected $event) => $event->reason === 'malformed_json');
});

// TESTING.md row 11 — unconfigured secret → 503, never fake-verify (origin
// rule): no event, but an error log entry on the `webhook-guard` channel.
test('unconfigured_secret_returns_503', function () {
    $this->configureWebhookGuard(['providers' => ['stripe' => ['signer' => StripeSigner::class, 'secret' => null]]]);
    $channel = $this->spyWebhookGuardLogChannel();
    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(503);
    $response->assertExactJson(['error' => ['code' => 'signer_unavailable']]);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    Event::assertNotDispatched(WebhookRejected::class);
    Event::assertNotDispatched(WebhookReceived::class);
    Event::assertNotDispatched(WebhookProcessed::class);

    $channel->shouldHaveReceived('error')->atLeast()->once()->withArgs(
        fn (string $message, array $context) => str_contains($message, 'SIGNER_UNAVAILABLE') && $context['provider'] === 'stripe',
    );
});

// TESTING.md fail-closed supplement — controller without the middleware's
// verification attribute throws and processes nothing (contract §5).
test('controller_without_middleware_throws', function () {
    Queue::fake();

    $request = Request::create('/webhooks/stripe', 'POST', [], [], [], [], StripeSignatures::body());

    expect(fn () => (new TestWebhookController)->handle($request))->toThrow(RuntimeException::class);

    $this->assertDatabaseCount('webhook_events', 0);
    Queue::assertNothingPushed();
    expect(app(TestHandler::class)->handled)->toBe([]);
});

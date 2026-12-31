<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Facades\WebhookGuard;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;

beforeEach(function () {
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

// TESTING.md M6 gate — the route appears in the collection as POST with the
// verification middleware and the provider/handler pinned as defaults.
test('facade_registers_post_route_with_verification_middleware', function () {
    $route = WebhookGuard::route('/webhooks/facade-stripe', StripeSigner::class, TestHandler::class);

    expect($route)->toBeInstanceOf(Route::class);

    $registered = app(Router::class)->getRoutes()->match(
        Request::create('/webhooks/facade-stripe', 'POST'),
    );

    expect($registered->uri())->toBe('webhooks/facade-stripe');
    expect($registered->methods())->toContain('POST');
    expect($registered->gatherMiddleware())->toContain('WebhookGuard\Http\Middleware\VerifyWebhookSignature:stripe,WebhookGuard\Signers\StripeSigner');
    expect($registered->defaults)->toBe([
        'webhook-guard-provider' => 'stripe',
        'webhook-guard-handler' => TestHandler::class,
    ]);
});

// TESTING.md M6 gate — end-to-end through the facade route: behaves exactly
// like the manual wiring of M2/M3 (202, row, exactly one push, event).
test('facade_route_dispatches_end_to_end', function () {
    WebhookGuard::route('/webhooks/facade-stripe', StripeSigner::class, TestHandler::class)
        ->name('stripe.webhooks');

    expect(route('stripe.webhooks'))->toContain('/webhooks/facade-stripe');

    $body = StripeSignatures::body();

    $response = $this->postSigned('/webhooks/facade-stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);
    $this->assertDatabaseHas('webhook_events', ['provider' => 'stripe', 'event_id' => StripeSignatures::EVENT_ID, 'status' => 'pending']);
    Queue::assertPushed(ProcessWebhook::class, 1);
    Queue::assertPushed(ProcessWebhook::class, fn (ProcessWebhook $job) => $job->handlerClass === TestHandler::class);
    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event) => $event->provider === 'stripe');
});

// TESTING.md M6 gate — unregistered signer throws at registration time.
test('unmapped_signer_throws_at_registration', function () {
    $this->configureWebhookGuard(['providers' => []]);

    expect(fn () => WebhookGuard::route('/webhooks/none', StripeSigner::class, TestHandler::class))
        ->toThrow(InvalidArgumentException::class, 'not mapped');
});

// TESTING.md M6 gate — the same signer under two providers is ambiguous.
test('ambiguous_signer_mapping_throws_at_registration', function () {
    $this->configureWebhookGuard(['providers' => [
        'stripe' => ['signer' => StripeSigner::class, 'secret' => 'one'],
        'stripe-two' => ['signer' => StripeSigner::class, 'secret' => 'two'],
    ]]);

    expect(fn () => WebhookGuard::route('/webhooks/ambiguous', StripeSigner::class, TestHandler::class))
        ->toThrow(InvalidArgumentException::class, 'mapped more than once');
});

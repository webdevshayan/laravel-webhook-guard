<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Events\WebhookProcessed;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Events\WebhookRejected;
use WebhookGuard\Facades\WebhookGuard;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Repositories\WebhookEventRepository;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;

/*
 * Review artifact for PR #10 — behaviors verified independently of the
 * builder's own suites, against contracts/package.md:
 *
 * 1. §7 replay semantics exercised through the FACADE-registered route with
 *    two real requests: duplicate acks 200, the row is untouched, the job is
 *    dispatched exactly once, and WebhookReceived still fires for the
 *    duplicate (every verified request — the builder's suites never assert
 *    WebhookReceived on the second delivery).
 * 2. §6 route:cache safety: the exact Artisan route:cache routine
 *    (prepareForSerialization + var_export of compile() + setCompiledRoutes)
 *    succeeds on a facade-registered route, and a real signed POST through
 *    the cached router still verifies and dispatches.
 * 3. §1/§9 queue contract: a configured queue name routes the wrapper job
 *    (previously only the null/default path was covered).
 */

beforeEach(function () {
    $this->configureWebhookGuard();
    Queue::fake();
    Event::fake();
});

test('facade_route_replay_acks_duplicate_and_fires_webhook_received_for_every_verified_request', function () {
    WebhookGuard::route('/webhooks/facade-stripe', StripeSigner::class, TestHandler::class);

    $body = StripeSignatures::body();
    $header = StripeSignatures::header($body);

    $this->postSigned('/webhooks/facade-stripe', $body, $header)
        ->assertStatus(202)
        ->assertExactJson(['status' => 'accepted']);

    $firstRow = DB::table(WebhookEventRepository::TABLE)->first();

    // identical redelivery, byte for byte
    $this->postSigned('/webhooks/facade-stripe', $body, $header)
        ->assertStatus(200)
        ->assertExactJson(['status' => 'duplicate']);

    // §7 "untouched": still exactly one row, still the original pending record
    expect(DB::table(WebhookEventRepository::TABLE)->count())->toBe(1);

    $rowAfterReplay = DB::table(WebhookEventRepository::TABLE)->first();
    expect($rowAfterReplay->status)->toBe('pending');
    expect($rowAfterReplay->payload)->toBe($firstRow->payload);
    expect($rowAfterReplay->processed_at)->toBeNull();
    expect($rowAfterReplay->exception)->toBeNull();

    // replay never re-dispatches
    Queue::assertPushed(ProcessWebhook::class, 1);
    Queue::assertPushed(ProcessWebhook::class, fn (ProcessWebhook $job) => $job->handlerClass === TestHandler::class);

    // §7: WebhookReceived fires for EVERY verified request, including duplicates
    Event::assertDispatched(WebhookReceived::class, 2);
    Event::assertNotDispatched(WebhookRejected::class);

    // replay ⇒ processed exactly once when the captured wrapper runs
    $job = Queue::pushedJobs()[ProcessWebhook::class][0]['job'];
    $job->handle(app(WebhookEventRepository::class));

    Event::assertDispatchedTimes(WebhookProcessed::class, 1);
});

test('facade_route_survives_the_route_cache_round_trip', function () {
    WebhookGuard::route('/webhooks/facade-stripe', StripeSigner::class, TestHandler::class)
        ->name('stripe.webhooks');

    $router = app(Router::class);

    // exactly what RouteCacheCommand::handle() does before writing the file
    foreach ($router->getRoutes() as $route) {
        $route->prepareForSerialization();
    }

    // and exactly what the cached stub executes: setCompiledRoutes(var_export(compile()))
    eval(sprintf("app('router')->setCompiledRoutes(%s);", var_export($router->getRoutes()->compile(), true)));

    // the router now serves routes from the compiled (cached) collection
    $cached = $router->getRoutes()->match(Request::create('/webhooks/facade-stripe', 'POST'));

    expect($cached->uri())->toBe('webhooks/facade-stripe');
    expect($cached->defaults)->toBe([
        'webhook-guard-provider' => 'stripe',
        'webhook-guard-handler' => TestHandler::class,
    ]);
    expect($cached->gatherMiddleware())->toContain(
        'WebhookGuard\Http\Middleware\VerifyWebhookSignature:stripe,WebhookGuard\Signers\StripeSigner',
    );

    // verification still works end to end through the cached route: the
    // middleware re-resolves from its string form and accepts a real signature
    $body = StripeSignatures::body();

    $this->postSigned('/webhooks/facade-stripe', $body, StripeSignatures::header($body))
        ->assertStatus(202)
        ->assertExactJson(['status' => 'accepted']);

    Queue::assertPushed(ProcessWebhook::class, 1);
    $this->assertDatabaseHas(WebhookEventRepository::TABLE, [
        'provider' => 'stripe',
        'event_id' => StripeSignatures::EVENT_ID,
        'status' => 'pending',
    ]);
});

test('config_queue_name_routes_the_wrapper_job', function () {
    $this->configureWebhookGuard(['queue' => 'webhooks-inbox']);
    $this->wireSignedStripeRoute();

    $body = StripeSignatures::body();

    $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body))
        ->assertStatus(202)
        ->assertExactJson(['status' => 'accepted']);

    Queue::assertPushedOn('webhooks-inbox', ProcessWebhook::class);
    Queue::assertPushed(ProcessWebhook::class, fn (ProcessWebhook $job) => $job->queue === 'webhooks-inbox');
    Queue::assertPushed(ProcessWebhook::class, 1);
});

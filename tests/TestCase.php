<?php

namespace WebhookGuard\Tests;

use Illuminate\Log\LogManager;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Orchestra\Testbench\TestCase as TestbenchTestCase;
use WebhookGuard\Http\Middleware\VerifyWebhookSignature;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;
use WebhookGuard\Tests\Support\TestWebhookController;
use WebhookGuard\WebhookGuardServiceProvider;

/**
 * Testbench base: boots the package provider and runs the webhook_events
 * migration against sqlite in-memory. Feature suites register their guarded
 * routes themselves (manual wiring or the facade).
 */
abstract class TestCase extends TestbenchTestCase
{
    protected function getPackageProviders($app): array
    {
        return [WebhookGuardServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->app->singleton(TestHandler::class);
    }

    /**
     * Point config at the test provider; individual tests override keys.
     *
     * @param  array{providers?: array<string, mixed>, tolerance?: int, queue?: ?string}  $overrides
     */
    protected function configureWebhookGuard(array $overrides = []): void
    {
        config()->set('webhook-guard.providers', $overrides['providers'] ?? [
            'stripe' => [
                'signer' => StripeSigner::class,
                'secret' => StripeSignatures::SECRET,
            ],
        ]);
        config()->set('webhook-guard.tolerance', $overrides['tolerance'] ?? 300);
        config()->set('webhook-guard.queue', $overrides['queue'] ?? null);
    }

    /** POST raw bytes with a signature header — signatures cover exact bytes. */
    protected function postSigned(string $uri, string $rawBody, string $signatureHeader): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
        ], $rawBody);
    }

    /** Register the manual middleware + controller wiring (contract §4/§5). */
    protected function wireSignedStripeRoute(): void
    {
        $this->app->make(Router::class)->post('/webhooks/stripe', [TestWebhookController::class, 'handle'])
            ->middleware(VerifyWebhookSignature::using('stripe', StripeSigner::class));
    }

    /**
     * Swap the log manager for spies; returns the spy receiving every
     * `webhook-guard` channel call so tests assert via shouldHaveReceived.
     */
    protected function spyWebhookGuardLogChannel(): MockInterface
    {
        $channel = Mockery::spy();
        $manager = Mockery::spy(LogManager::class);
        $manager->shouldReceive('channel')->with('webhook-guard')->andReturn($channel);

        $this->app->instance('log', $manager);

        return $channel;
    }
}

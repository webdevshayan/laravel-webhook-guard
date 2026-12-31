<?php

namespace WebhookGuard\Tests;

use Illuminate\Foundation\Testing\TestResponse;
use Orchestra\Testbench\TestCase as TestbenchTestCase;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;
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
}

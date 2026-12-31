<?php

namespace WebhookGuard\Http\Controllers;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use WebhookGuard\Contracts\WebhookVerification;
use WebhookGuard\Events\WebhookReceived;
use WebhookGuard\Http\Middleware\VerifyWebhookSignature;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Repositories\RecordOutcome;
use WebhookGuard\Repositories\WebhookEventRepository;

/**
 * Abstract base for guarded webhook endpoints (contract §5). Adopting apps
 * subclass it, pinning the provider name and the handler class; `handle` is
 * final. Pipeline: verification attribute (set by the middleware, ADR-001) →
 * `WebhookReceived` → idempotency record → dispatch on `New`, plain ack on
 * `Duplicate` (contract §7: replay never reprocesses).
 */
abstract class WebhookGuardController
{
    /** Provider name keying config('webhook-guard.providers'). */
    abstract protected function provider(): string;

    /** class-string of the user handler (contract §9). */
    abstract protected function handler(): string;

    /**
     * Fail-closed: without the verification attribute nothing is read, written
     * or dispatched — a `RuntimeException` escapes (ADR-001).
     */
    final public function handle(Request $request): JsonResponse
    {
        $verification = $request->attributes->get(VerifyWebhookSignature::ATTRIBUTE);

        if (! $verification instanceof WebhookVerification) {
            throw new RuntimeException(
                'WebhookGuard: verification attribute missing — mount this controller behind VerifyWebhookSignature middleware.',
            );
        }

        $provider = $this->provider();
        $eventId = $verification->eventId ?? '';

        event(new WebhookReceived($provider, $eventId, $verification->eventType, $verification->payload ?? []));

        if ($this->repository()->record($provider, $eventId, $verification->eventType, $verification->payload ?? []) === RecordOutcome::Duplicate) {
            return new JsonResponse(['status' => 'duplicate']);
        }

        $this->dispatch(new ProcessWebhook(
            $provider,
            $eventId,
            $verification->eventType,
            $verification->payload ?? [],
            $this->handler(),
        ));

        return new JsonResponse(['status' => 'accepted'], 202);
    }

    private function repository(): WebhookEventRepository
    {
        return app(WebhookEventRepository::class);
    }

    /** Push the wrapper job onto config('webhook-guard.queue') (null = default). */
    private function dispatch(ProcessWebhook $job): void
    {
        $queue = config('webhook-guard.queue');

        app(BusDispatcher::class)->dispatch(is_string($queue) && $queue !== '' ? $job->onQueue($queue) : $job);
    }
}

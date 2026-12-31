<?php

namespace WebhookGuard\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Throwable;
use WebhookGuard\Data\WebhookEvent;
use WebhookGuard\Events\WebhookProcessed;
use WebhookGuard\Repositories\WebhookEventRepository;
use WebhookGuard\Support\WebhookGuardLog;

/**
 * Internal ShouldQueue wrapper (contract §9). Carries
 * (provider, eventId, eventType, payload, handlerClass) to the queue named in
 * `config('webhook-guard.queue')`. Failure containment: a handler Throwable is
 * caught, recorded (status failed + exception column) and error-logged on the
 * `webhook-guard` channel — never rethrown, so the queue records success and
 * no retry storm starts. Unknown event types reach the handler untouched;
 * filtering is the handler's concern. The failure log JSON-encodes the event
 * id and exception message: both can carry newlines from provider-shaped
 * data, and the message itself is written raw by the log writer, so only the
 * encoded form keeps the log line format unforgable (context arrays are
 * JSON-encoded by the writer regardless).
 */
final class ProcessWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly array $payload,
        public readonly string $handlerClass,
    ) {}

    /** Runs on the worker (or synchronously under the sync driver). */
    public function handle(WebhookEventRepository $repository): void
    {
        try {
            $this->invokeHandler();
            $repository->markProcessed($this->provider, $this->eventId);
            event(new WebhookProcessed($this->provider, $this->eventId, $this->eventType));
        } catch (Throwable $exception) {
            $repository->markFailed($this->provider, $this->eventId, $exception->getMessage());
            WebhookGuardLog::error('HANDLER_FAILED', sprintf(
                'webhook-guard: handler %s failed for %s event %s: %s',
                $this->handlerClass,
                $this->provider,
                json_encode($this->eventId),
                json_encode($exception->getMessage()),
            ), ['provider' => $this->provider, 'event_id' => $this->eventId]);
        }
    }

    /** Resolve the user handler from the container and hand it the DTO. */
    private function invokeHandler(): void
    {
        $handler = app($this->handlerClass);

        if (! is_object($handler) || ! method_exists($handler, 'handle')) {
            throw new RuntimeException(sprintf(
                'WebhookGuard: handler %s must be a container-resolvable class with handle(WebhookEvent): void.',
                $this->handlerClass,
            ));
        }

        $handler->handle(new WebhookEvent($this->provider, $this->eventId, $this->eventType, $this->payload));
    }
}

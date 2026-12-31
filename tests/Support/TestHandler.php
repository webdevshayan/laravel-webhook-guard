<?php

namespace WebhookGuard\Tests\Support;

use RuntimeException;
use WebhookGuard\Data\WebhookEvent;

/**
 * Container-resolvable user handler (contract §9 shape). Records every
 * invocation so tests can assert exactly-once processing; flips to throwing
 * for the failure-path tests.
 */
final class TestHandler
{
    /** @var list<array{provider: string, eventId: string, eventType: ?string}> */
    public array $handled = [];

    public bool $shouldThrow = false;

    /** Contract §9 handler signature. */
    public function handle(WebhookEvent $event): void
    {
        $this->handled[] = [
            'provider' => $event->provider,
            'eventId' => $event->eventId,
            'eventType' => $event->eventType,
        ];

        if ($this->shouldThrow) {
            throw new RuntimeException('test handler exploded');
        }
    }
}

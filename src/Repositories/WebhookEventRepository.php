<?php

namespace WebhookGuard\Repositories;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use PDOException;

/**
 * Persistence for the idempotency table `webhook_events` (contract §8).
 * Recording is a plain INSERT: a caught unique-constraint violation means
 * "duplicate" — there is deliberately no exists() pre-check, so concurrent
 * deliveries cannot slip through a TOCTOU window (ADR-002).
 */
final class WebhookEventRepository
{
    /** Idempotency table (contract §8). */
    public const TABLE = 'webhook_events';

    /** SQLSTATE codes signaling a unique-constraint violation (mysql/sqlite/pgsql). */
    private const UNIQUE_SQLSTATES = ['23000', '23505'];

    /** Injected DatabaseManager; connections resolve per call. */
    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * Claim the (provider, event_id) slot. Returns `Duplicate` when the row
     * already exists; never throws for duplicates and never leaks the
     * unique-violation exception. `$eventType` is carried per the plan
     * signature; the §8 schema persists the full envelope, which contains it.
     *
     * @param  array<string, mixed>  $payload  Full decoded envelope.
     */
    public function record(string $provider, string $eventId, ?string $eventType, array $payload): RecordOutcome
    {
        $encoded = json_encode($payload);

        try {
            $this->db->connection()->table(self::TABLE)->insert([
                'provider' => $provider,
                'event_id' => $eventId,
                'payload' => is_string($encoded) ? $encoded : '{}',
                'status' => 'pending',
            ]);
        } catch (QueryException $exception) {
            if (! $this->isUniqueViolation($exception)) {
                throw $exception;
            }

            return RecordOutcome::Duplicate;
        }

        return RecordOutcome::New;
    }

    /** Handler returned without throwing (contract §9): processed_at set now. */
    public function markProcessed(string $provider, string $eventId): void
    {
        $this->forDelivery($provider, $eventId)->update([
            'status' => 'processed',
            'processed_at' => Carbon::now(),
        ]);
    }

    /**
     * Handler threw (contract §9): status failed + exception stored,
     * processed_at deliberately untouched (origin semantics).
     */
    public function markFailed(string $provider, string $eventId, string $exceptionText): void
    {
        $this->forDelivery($provider, $eventId)->update([
            'status' => 'failed',
            'exception' => $exceptionText,
        ]);
    }

    /**
     * Unique-constraint violations surface as SQLSTATE 23000 (mysql/sqlite)
     * or 23505 (pgsql) with a unique/duplicate message; anything else is a
     * real storage error and must propagate.
     */
    private function isUniqueViolation(QueryException $exception): bool
    {
        $previous = $exception->getPrevious();
        $sqlState = $previous instanceof PDOException ? (string) $previous->getCode() : '';

        $stateMatches = in_array($sqlState, self::UNIQUE_SQLSTATES, true)
            || preg_match('/SQLSTATE\[(23000|23505)\]/', $exception->getMessage()) === 1;

        return $stateMatches && preg_match('/unique|duplicate/i', $exception->getMessage()) === 1;
    }

    private function forDelivery(string $provider, string $eventId): Builder
    {
        return $this->db->connection()->table(self::TABLE)
            ->where('provider', $provider)
            ->where('event_id', $eventId);
    }
}

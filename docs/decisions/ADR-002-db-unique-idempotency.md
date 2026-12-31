# ADR-002: Idempotency via DB unique constraint, not cache locks

**Date:** 2026-12-31 · **Status:** Accepted

## Context
Producers retry: the origin contract states Stripe redelivers until acked, and handler failure
leaves `processed_at` null. Deliveries can also race (two workers receive one event before
either finishes). Cache locks are ephemeral — TTL expiry, store-specific semantics, lost on
flush/redeploy — and a check-then-set lock leaves a race window between check and dispatch.

## Decision
Table `webhook_events` with `UNIQUE(provider, event_id)`. Recording is an INSERT whose caught
unique-constraint violation means "duplicate" — no `exists()` pre-check (no TOCTOU). Duplicate ⇒
ack 200, no re-dispatch. `status`/`processed_at` are updated by the queued wrapper after the
handler returns (origin: processed_at set after handler success).

## Rationale (domain)
- Billing events must not double-apply across queue redelivery and horizontal workers; the DB
  constraint is durable beyond any cache TTL and survives restarts — required by the origin's
  deployment topology (slotwise ADR-004: serverless + heartbeat drain, Horizon self-host).
- The same table doubles as the support/observability record (payload, status, exception).

## Consequences
- One row per delivered event (accepted write amplification).
- Redelivery of a FAILED event acks 200 without reprocessing (no retry storm); recovery is
  operational, never automatic.
- Schema stays portable (191-char id, JSON payload) for sqlite/pgsql/mysql.

**Gates:** Pest: unique-violation-as-duplicate test, replay-processed-once test (TESTING.md row 5);
migration schema test (M3).

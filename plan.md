# laravel-webhook-guard — Build Plan

Standalone Composer package extracted from the Slotwise billing webhook flow (context:
`slotwise/contracts/billing.md` "Webhook flow", slotwise ADR-004 for queue topology). Scope is
**fixed**: signature-verification middleware + controller base; Stripe adapter (constant-time
compare via `hash_equals`); extensible `Signer` interface; idempotency table `webhook_events`
(unique `provider` + `event_id`); replay protection (configurable window, default 5 min);
queued processing dispatching to a user-defined job; events `WebhookReceived` /
`WebhookProcessed` / `WebhookRejected`; config (providers map, tolerance window, queue name);
migration published via `vendor:publish`; facade
`WebhookGuard::route('/webhooks/stripe', StripeSigner::class, ProcessStripeEvent::class)`.
Anything not listed there is out of scope. PHP >= 8.2, Laravel 11 & 12.

Behavior is pinned once in `contracts/package.md` (the single source of truth). Every milestone
below gates against it. Standing gates on every milestone: **Pint** (`--test --dirty`, laravel
preset), **PHPStan** (level 8, `src/` + `config/`), **Pest** suite green, **CI** workflow green
on the full matrix (PHP 8.2/8.3 x Laravel 11.*/12.* plus a prefer-lowest job).

## M0 — Package skeleton and CI harness

Build: `composer.json` (`laravel-webhook-guard`, constraint `php: ^8.2`,
`illuminate/contracts: ^11.0|^12.0`, dev: `orchestra/testbench`, `pestphp/pest`,
`phpstan/phpstan`, `laravel/pint`); service provider registering config merge + publish tags
(`webhook-guard-config`, `webhook-guard-migrations`); `config/webhook-guard.php` with the exact
keys of contract §1 (providers map empty, `tolerance = 300`, `queue = null`); `.github/workflows/ci.yml`.

- **Test gate:** Pest smoke test — testbench app boots the provider, `config('webhook-guard.tolerance') === 300`,
  `vendor:publish` writes both files; `composer validate` passes in CI.
- **Acceptance criteria:** package installs into a Laravel 11 and a Laravel 12 testbench app;
  no route is registered yet; CI matrix runs green on an empty-but-real suite.

## M1 — Signer contract + Stripe adapter

Build: `WebhookGuard\Contracts\Signer` interface, `WebhookVerification` value object,
`VerificationStatus` enum, `WebhookGuard\Signers\StripeSigner` (contract §2–§3): HMAC-SHA256 over
`"{t}.{rawBody}"`, `hash_equals` compare, header-timestamp tolerance check, JSON decode,
`id`/`type` extraction. No Request or container dependency — pure (rawBody, headers, secret,
tolerance) in, `WebhookVerification` out.

- **Test gate:** Pest unit tests = TESTING.md C-series (constant-time section: mutation matrix,
  length variants, seam assertion) + U-series (fixture-signed valid, tampered, wrong secret,
  missing header, unparsable header scheme, stale at `tolerance`/`tolerance+1`, malformed JSON,
  envelope without `id`); PHPStan level 8 clean.
- **Acceptance criteria:** signer is framework-free and passes the C/U series; the only
  signature comparison is the single `hash_equals` call (C4 seam test).

## M2 — HTTP layer: middleware + controller base

Build: `VerifyWebhookSignature` middleware (`::using(provider, signer)`, contract §4) and
abstract `WebhookGuardController` (contract §5). Middleware: secret missing -> 503 + error log
(origin rule: config error must never fake-verify); delegates to signer; `Valid` -> bind
`WebhookVerification` as request attribute and continue; otherwise -> JSON error response
(contract §7), fire `WebhookRejected`, log with reason code, short-circuit. Controller base:
verification attribute absent -> `RuntimeException` (fail-closed); otherwise record + dispatch
per contract §7. Fires `WebhookReceived` on every verified request.

- **Test gate:** Pest feature tests = TESTING.md rows 1, 2, 3, 4, 6, 7, 8, 11 (response matrix
  incl. 503); every reject asserts no DB row and no job pushed.
- **Acceptance criteria:** exact status codes and JSON bodies of contract §7; rejects write
  nothing anywhere; fail-closed test (controller without middleware throws, processes nothing).

## M3 — Idempotency: migration + repository

Build: published migration creating `webhook_events` (contract §8: `provider` VARCHAR(32),
`event_id` VARCHAR(191), `payload` JSON, `status` VARCHAR(16) default `pending`,
`exception` TEXT nullable, `processed_at` nullable, timestamps, UNIQUE(provider, event_id);
portable types only — sqlite/pgsql/mysql-safe) and `WebhookEventRepository`:
`record(provider, eventId, eventType, payload): RecordOutcome` — INSERT and interpret a caught
unique-constraint violation as `Duplicate` (no `exists()` pre-check, no TOCTOU window);
`markProcessed(...)`, `markFailed(..., exceptionText)`.

- **Test gate:** Pest DB tests — new event -> `New`; same insert again -> `Duplicate` without
  exception leak; schema has the unique constraint; `vendor:publish --tag=webhook-guard-migrations`
  creates the migration file.
- **Acceptance criteria:** schema matches contract §8 exactly; duplicate recording never throws
  and never returns `New`.

## M4 — Replay protection + config wiring

Build: thread `config('webhook-guard.tolerance')` from middleware into the signer; map
`StaleTimestamp` to 400 / `stale_timestamp`; log with a distinct code (origin: `REPLAY_REJECTED`).

- **Test gate:** Pest feature test = TESTING.md row 6 (header timestamp `now - tolerance - 1` ->
  400, nothing processed) plus unit boundary tests at exactly `tolerance` (valid) and
  `tolerance + 1` (stale); a config-override test (`tolerance = 10` flips the outcome).
- **Acceptance criteria:** window is fully config-driven; changing `tolerance` changes behavior;
  valid-signature + stale-timestamp requests are rejected before any DB write.

## M5 — Queued processing + lifecycle events

Build: `WebhookGuard\Jobs\ProcessWebhook` (ShouldQueue wrapper, contract §9) dispatched on
`config('webhook-guard.queue')` carrying (provider, eventId, eventType, payload, handler class);
`WebhookEvent` DTO; user handler invoked via container as `handle(WebhookEvent $event): void`;
success -> `status = processed`, `processed_at = now`, fire `WebhookProcessed`; `Throwable` ->
caught, error-logged (channel `webhook-guard`), `status = failed`, `exception` column set,
**no rethrow** (queue sees success — no retry storm). Unknown event types: recorded + dispatched;
filtering is the handler's concern (origin: stored + acked + ignored).

- **Test gate:** Pest tests = TESTING.md rows 1, 5, 9, 12 — dispatch once, replay processed once
  (second request 200, still exactly one job), handler throws -> caught + logged + `failed` +
  no retry, unknown type recorded + acked.
- **Acceptance criteria:** exactly-once dispatch per event_id; failure path never propagates;
  `processed_at` set only after handler success (origin semantics preserved).

## M6 — Facade + route registration

Build: `WebhookGuard` facade -> `WebhookGuardRegistrar::route($path, $signer, $job)` (contract
§6): resolves provider name by scanning `config('webhook-guard.providers')` for the signer class
(absent or ambiguous -> `InvalidArgumentException` at registration), registers POST route with
`VerifyWebhookSignature::using($provider, $signer)` to the package controller (which uses
`$job` as handler), returns the `Route` for further `->name()`/`->middleware()`.

- **Test gate:** Pest tests — route appears in the route collection as POST with the middleware;
  end-to-end request through the facade-registered route returns 202 and dispatches; missing /
  ambiguous signer mapping throws.
- **Acceptance criteria:** contract §6 signatures exact; facade route behaves identically to the
  manual middleware + controller wiring of M2/M3.

## M7 — Release sweep: docs, gates, tag

Build: final pass over `contracts/package.md` row by row; `CHANGELOG.md` 0.1.0 entry; tag `v0.1.0`.

- **Test gate:** full Pest matrix green on CI matrix {8.2, 8.3} x {11.*, 12.*} + prefer-lowest;
  PHPStan 8; Pint clean; every TESTING.md row traced to a passing test.
- **Acceptance criteria:** every contract §1–§11 row verified by a named test; release tagged.

## Extraction-context deltas recorded for integration

- Origin (`billing.md`) maps signature failure and stale replay both to **400 SIGNATURE_INVALID**;
  this package pins **401** (bad/missing signature) and **400** (stale, malformed) — see contract
  §7 and §11. Adopting apps own any response-envelope mapping.
- Origin relies on Stripe retries after handler failure; the package replaces that with
  caught + logged failures (no retry storm) — redelivery stays safe via idempotency.
- Origin's 503-on-missing-secret rule is preserved (contract §7, TESTING.md row 11).

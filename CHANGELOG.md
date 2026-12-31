# Changelog

All notable changes to `webdevshayan/laravel-webhook-guard` are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com); versions follow the
SemVer policy in `contracts/package.md` §11 (pre-1.0: MINOR may break, documented).

## [0.1.1] - 2026-12-31

Security and quality review pass. No public-API changes; adoption requires no action.

### Security

- Security review of the webhook endpoint surface, documented as `docs/THREAT-MODEL.md`
  (trust boundaries, attacker capabilities pinned by tests, post-authentication signing
  oracle, CSRF posture, log-forgery analysis).
- **Fixed (LOW, log forgery):** the `HANDLER_FAILED` failure-log message embedded the raw
  event id and exception message, so a secret holder could mint an envelope whose `id`
  carries newlines and forge log lines. Both fields are now JSON-encoded into the message;
  pinned by `tests/Security/PostAuthLogInjectionTest.php`.
- New exploit suite (13 tests in `tests/Security/`): pre-auth log injection via the
  `Stripe-Signature` header (rejection logs contain zero attacker bytes), oversized bodies
  (bad signature → 401 before JSON decode; valid → linear memory, asserted bound), the
  signature-comparison seam (source-seam structural pin + all candidate variants route
  through it), mass-assignment/hydration (opaque JSON `payload` column, no Eloquent
  hydration), and CSRF posture (POST-only routes, stateless responses).

### Changed

- Quality sweep: docblock coverage, named constants for magic numbers, function-size
  trims, Pint fixers — no behavior changes.

## [0.1.0] - 2026-12-31

Initial release, extracted from the Slotwise billing webhook flow.

### Added

- `WebhookGuard\Contracts\Signer` interface + `WebhookVerification` value object +
  `VerificationStatus` enum (contract §2–§3).
- `WebhookGuard\Signers\StripeSigner`: `t=…,v1=…` header scheme, HMAC-SHA256 over
  `"{t}.{rawBody}"`, constant-time comparison via a single `hash_equals` seam,
  signature compared before the tolerance check, multiple `v1` values for key rotation.
- `WebhookGuard\Http\Middleware\VerifyWebhookSignature` with fixed 401/400/503 responses
  (contract §7), `WebhookRejected` on reject paths, fail-closed 503 on missing secret.
- `WebhookGuard\Http\Controllers\WebhookGuardController` abstract base (fail-closed,
  contract §5) and `RouteWebhookController` behind the facade.
- `WebhookGuard\Facades\WebhookGuard::route(path, signer, job)` (contract §6) with
  registration-time provider resolution from the config map.
- Idempotency: published `webhook_events` migration with `UNIQUE(provider, event_id)`
  (contract §8) and `WebhookEventRepository` with INSERT-based duplicate detection.
- `WebhookGuard\Jobs\ProcessWebhook` queued wrapper (contract §9): handler failures are
  caught + logged + recorded, never rethrown (no retry storm).
- Lifecycle events `WebhookReceived` / `WebhookProcessed` / `WebhookRejected` (contract §10).
- Config `webhook-guard.php` (providers map, tolerance=300, queue=null; contract §1) and the
  `webhook-guard` logging channel fallback.
- Test suite: full `docs/TESTING.md` matrix (C/U signer series + feature response matrix),
  CI on PHP 8.2/8.3 × Laravel 11/12 + one prefer-lowest job, PHPStan level `max`, Pint.

### Non-goals (v0.1)

Redelivery never reprocesses; recovery is operational (no artisan re-dispatch/replay
command); no per-provider tolerance/queue; PHP 8.4 support is future work.

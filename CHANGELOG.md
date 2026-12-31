# Changelog

All notable changes to `webdevshayan/laravel-webhook-guard` are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com); versions follow the
SemVer policy in `contracts/package.md` §11 (pre-1.0: MINOR may break, documented).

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

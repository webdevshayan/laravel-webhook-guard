# laravel-webhook-guard

Webhook **signature verification**, **idempotency** and **replay protection** for Laravel —
extracted from a production booking platform (Stripe billing flow), generalized to any
HMAC-signing provider via a pure `Signer` extension point.

One line to mount a fully guarded webhook endpoint:

```php
WebhookGuard::route('/webhooks/stripe', StripeSigner::class, ProcessStripeEvent::class);
```

You get: a fail-closed verification middleware with fixed 401/400/503 responses, a
durable `webhook_events` idempotency table (replays ack `200 duplicate` and are **never
reprocessed**), a replay window driven by config, queued processing through your own
handler job, and lifecycle events (`WebhookReceived`, `WebhookProcessed`, `WebhookRejected`).

- **Requirements:** PHP `^8.2`, Laravel `^11.0|^12.0` (PHP 8.4 support is noted as future work).
- **License:** MIT.

## Installation

```bash
composer require webdevshayan/laravel-webhook-guard
```

The service provider auto-discovers. Publish config and migration:

```bash
php artisan vendor:publish --tag=webhook-guard-config
php artisan vendor:publish --tag=webhook-guard-migrations
php artisan migrate
```

## Quickstart

**1. Configure the provider** — `config/webhook-guard.php`:

```php
'providers' => [
    'stripe' => [
        'signer' => \WebhookGuard\Signers\StripeSigner::class,
        'secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],
],
```

A `null`/absent/empty secret is a configuration error: the package answers
`503 signer_unavailable` and logs — it never fake-verifies (fail-closed, not fail-open).

**2. Register the route** (e.g. in `routes/web.php` or a service provider's `boot()`):

```php
use WebhookGuard\Facades\WebhookGuard;
use WebhookGuard\Signers\StripeSigner;

WebhookGuard::route('/webhooks/stripe', StripeSigner::class, ProcessStripeEvent::class)
    ->name('webhooks.stripe');
```

The signer class must be mapped to **exactly one** provider in the config map — missing or
ambiguous mappings throw `InvalidArgumentException` at registration, never at request time.
Prefer manual wiring? Any controller can subclass the base directly:

```php
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle'])
    ->middleware(VerifyWebhookSignature::using('stripe', StripeSigner::class));
```

**3. Write the controller** (manual wiring only — the facade wires this for you):

```php
final class StripeWebhookController extends WebhookGuardController
{
    protected function provider(): string
    {
        return 'stripe';
    }

    protected function handler(): string
    {
        return ProcessStripeEvent::class;
    }
}
```

**4. Handle the event** — any container-resolvable class:

```php
final class ProcessStripeEvent
{
    public function handle(WebhookEvent $event): void
    {
        // $event->provider, $event->eventId, $event->eventType, $event->payload (full envelope)
        if ($event->eventType !== 'invoice.payment_succeeded') {
            return; // unknown types are recorded and acked; filtering is your concern
        }

        // your domain logic
    }
}
```

## Pipeline and response contract

Verification order is fixed: **secret check → signature compare → timestamp tolerance →
JSON parse → idempotency → dispatch**. Responses are `application/json`; the codes are not
configurable — adopt at your layer if your API needs different envelopes.

| condition | HTTP | body | row written | job dispatched | event |
|---|---|---|---|---|---|
| valid signature, new `event_id` | 202 | `{"status":"accepted"}` | `pending` | yes | `WebhookReceived` |
| valid signature, duplicate `event_id` | 200 | `{"status":"duplicate"}` | untouched | no | `WebhookReceived` |
| missing signature header | 401 | `{"error":{"code":"missing_signature_header"}}` | no | no | `WebhookRejected` |
| invalid signature (tampered, wrong secret, unparsable header) | 401 | `{"error":{"code":"invalid_signature"}}` | no | no | `WebhookRejected` |
| header timestamp older than `tolerance` | 400 | `{"error":{"code":"stale_timestamp"}}` | no | no | `WebhookRejected` |
| malformed JSON / no usable event id | 400 | `{"error":{"code":"malformed_json"}}` | no | no | `WebhookRejected` |
| provider secret not configured | 503 | `{"error":{"code":"signer_unavailable"}}` | no | no | none (error log) |

## Configuration reference

| key | type | default | meaning |
|---|---|---|---|
| `providers.<name>.signer` | `class-string<Signer>` | — (empty map) | signer class for that provider |
| `providers.<name>.secret` | `string\|null` | `null` | null/absent ⇒ 503; config errors never fake-verify |
| `tolerance` | `int` | `300` | replay window in seconds |
| `queue` | `string\|null` | `null` | queue for the wrapper job; `null` = Laravel default queue |

The idempotency table name is fixed (`webhook_events`) in v0.1.

## Events

Fired through Laravel's event dispatcher, all readonly:

- `WebhookGuard\Events\WebhookReceived(provider, eventId, eventType, payload)` — every verified
  request, **including duplicates**.
- `WebhookGuard\Events\WebhookProcessed(provider, eventId, eventType)` — the wrapper finished
  your handler without throwing (`status = processed`, `processed_at = now`).
- `WebhookGuard\Events\WebhookRejected(provider, reason, statusCode)` — any 401/400 path; the
  503 path logs instead of firing an event.

## Custom signers

Implement `WebhookGuard\Contracts\Signer` and add it to the providers map. Rules enforced by
the contract and pinned by the test suite: compare signatures with `hash_equals` **before**
evaluating timestamp tolerance (a tampered request must not learn whether it is stale), and
return `Valid` only when the envelope yields a parseable event id. `StripeSigner` (HMAC-SHA256
over `"{t}.{rawBody}"`, multiple `v1` values supported for key rotation) is the reference
implementation.

## Security notes

- The signature comparison is a single constant-time `hash_equals` seam; the test suite pins
  it structurally (source-seam assertion) and behaviorally (every single-byte mutation and
  length variant fails identically).
- The controller is fail-closed: without the middleware's verification attribute it throws
  and processes nothing — the request can never "fall through" to handling.
- Idempotency rides a database `UNIQUE(provider, event_id)` constraint, not a cache lock: no
  TTL expiry, no check-then-set race. Duplicate detection is the caught unique violation on
  INSERT — there is no `exists()` pre-check window.
- Handler failures are caught, recorded (`status = failed`, exception stored) and logged —
  **never rethrown**, so the queue records success and no retry storm starts.
- Failures log to the `webhook-guard` channel; the package registers a daily channel if your
  app does not define one (override `logging.channels.webhook-guard` to redirect).

## SemVer

Pre-1.0 (`0.x`): MINOR releases may break, documented in the CHANGELOG. From 1.0: changes to
interface signatures, config keys/defaults, migration schema, HTTP statuses/reason codes or
event constructor shapes are MAJOR; additive config, new status cases and new built-in
signers are MINOR; dropping PHP/Laravel support is MAJOR.

## Non-goals (v0.1)

- **Redelivery never reprocesses.** A redelivered (or duplicate) event acks without
  re-invoking your handler — including events that previously **failed** processing.
- **Recovery is operational, never automatic.** There is no artisan re-dispatch/replay
  command in v0.1; if you need to reprocess a failed event, do it deliberately (ops script,
  support tooling) rather than by redelivering.
- No per-provider tolerance/queue (single global window; additive config is a future MINOR).
- No retry/backoff orchestration, no dashboard, no auto-provider detection.
- PHP 8.4 support is future work.

## Development

```bash
composer install
vendor/bin/pest          # full matrix from docs/TESTING.md
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/pint --test
```

CI runs the Pest matrix (PHP 8.2/8.3 × Laravel 11/12 + one prefer-lowest job) plus PHPStan
(level `max`), Pint and `composer validate --strict`. See `docs/TESTING.md` for the exact
behavior matrix and `contracts/package.md` for the public API contract.

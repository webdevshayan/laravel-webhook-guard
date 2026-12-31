# laravel-webhook-guard — Public API Contract

Single source of truth for behavior. Every row below is gated by `docs/TESTING.md` and CI
(see `plan.md`). PHP >= 8.2 · Laravel 11.x & 12.x. All names are in the `WebhookGuard\*` namespace.

## 1. Config — `config/webhook-guard.php`

Published via `vendor:publish --tag=webhook-guard-config`.

| key | type | default | meaning |
|---|---|---|---|
| `providers.<name>.signer` | `class-string<Signer>` | — (empty map) | signer class for that provider |
| `providers.<name>.secret` | `string\|null` | `null` | null/absent ⇒ 503; config error must never fake-verify |
| `tolerance` | `int` | `300` | replay window in seconds (origin contract: 5 min) |
| `queue` | `string\|null` | `null` | queue for the wrapper job; `null` = Laravel default queue |

## 2. Signer interface

```php
namespace WebhookGuard\Contracts;

interface Signer
{
    /**
     * @param  string $rawBody  Raw, unmodified request body (signature input).
     * @param  array<string, string> $headers  Lowercase header name => first value.
     * @param  string $secret  providers.<name>.secret.
     * @param  int $tolerance  config('webhook-guard.tolerance').
     */
    public function verify(string $rawBody, array $headers, string $secret, int $tolerance): WebhookVerification;
}
```

Implementations MUST: use `hash_equals` for the signature comparison (constant time; never
`===`/`strcmp` on signature strings); compare the signature BEFORE evaluating timestamp tolerance
(a tampered request must not reveal whether its timestamp is stale); return `Valid` only when the
envelope yields a parseable `eventId`, otherwise `MalformedBody`.

## 3. Value objects

```php
enum VerificationStatus: string
{
    case Valid = 'valid';
    case InvalidSignature = 'invalid_signature';   // 401
    case StaleTimestamp = 'stale_timestamp';       // 400
    case MissingHeader = 'missing_header';         // 401
    case MalformedBody = 'malformed_body';         // 400
}

final class WebhookVerification
{
    public function __construct(
        public readonly VerificationStatus $status,
        public readonly ?string $eventId = null,
        public readonly ?string $eventType = null,
        public readonly ?array $payload = null,
    ) {}
}
```

## 4. Middleware

```php
final class VerifyWebhookSignature
{
    public static function using(string $provider, string $signer): self;
    public function handle(\Illuminate\Http\Request $request, \Closure $next): mixed;
}
```

Resolves the signer via the container, reads `providers.<provider>.secret`. Secret missing ⇒
503 `signer_unavailable` + error log. `Valid` ⇒ binds `WebhookVerification` as a request
attribute (key `webhook-guard.verification`) and continues. Any other status ⇒ JSON response per
§7, fires `WebhookRejected`, logs with the reason code, short-circuits (no further middleware).

## 5. Controller base

```php
abstract class WebhookGuardController
{
    abstract protected function provider(): string;
    abstract protected function handler(): string;   // class-string of the user handler (§9)
    final public function handle(\Illuminate\Http\Request $request): \Illuminate\Http\JsonResponse;
}
```

Reads the `webhook-guard.verification` request attribute. Attribute absent (middleware did not
run) ⇒ throws `RuntimeException` — fail-closed, nothing is processed. Otherwise: record +
dispatch per §7.

## 6. Facade

```php
WebhookGuard::route(string $path, string $signer, string $job): \Illuminate\Routing\Route;
```

Registers `POST $path` with `VerifyWebhookSignature::using($provider, $signer)` pointing at the
package controller (handler = `$job`). Provider name resolved by scanning
`config('webhook-guard.providers')` for the signer class; absent or ambiguous mapping ⇒
`InvalidArgumentException` at registration. Returns the `Route` (callers may `->name()`,
`->middleware()` further). `WebhookGuard` is a standard Laravel facade (accessor `webhook-guard`).

## 7. Pipeline order + HTTP responses

Order: secret check → signature compare → timestamp tolerance → JSON parse → idempotency → dispatch.
Responses are `application/json` for every status.

| condition | HTTP | body | row written | job dispatched | event |
|---|---|---|---|---|---|
| valid signature, new `event_id` | 202 | `{"status":"accepted"}` | `pending` | yes | `WebhookReceived` |
| valid signature, duplicate `event_id` | 200 | `{"status":"duplicate"}` | untouched | no | `WebhookReceived` |
| missing signature header | 401 | `{"error":{"code":"missing_signature_header"}}` | no | no | `WebhookRejected` |
| invalid signature (tampered body, wrong secret, unparsable header) | 401 | `{"error":{"code":"invalid_signature"}}` | no | no | `WebhookRejected` |
| header timestamp older than `tolerance` | 400 | `{"error":{"code":"stale_timestamp"}}` | no | no | `WebhookRejected` |
| malformed JSON, or envelope without usable event id | 400 | `{"error":{"code":"malformed_json"}}` | no | no | `WebhookRejected` |
| provider secret not configured | 503 | `{"error":{"code":"signer_unavailable"}}` | no | no | none (error log) |

`WebhookReceived` fires for every verified request including duplicates; duplicates never
re-dispatch (replay ⇒ processed once). Rejections write nothing anywhere.

## 8. Idempotency table

Published via `vendor:publish --tag=webhook-guard-migrations`. Table `webhook_events`:

| column | type | notes |
|---|---|---|
| `id` | bigIncrements | PK |
| `provider` | VARCHAR(32) | config provider name |
| `event_id` | VARCHAR(191) | provider event id (191 = portable index width) |
| `payload` | JSON | full decoded envelope |
| `status` | VARCHAR(16), default `pending` | `pending` \| `processed` \| `failed` |
| `exception` | TEXT, nullable | handler exception message (M5 failure path) |
| `processed_at` | TIMESTAMP, nullable | set only after handler success (origin semantics) |
| + `timestamps()` | — | — |

Constraint: `UNIQUE(provider, event_id)`. Recording = INSERT; a caught unique-constraint
violation ⇒ duplicate (no `exists()` pre-check). Portable column types (sqlite/pgsql/mysql safe).

## 9. Queue + handler contract

The package dispatches its internal `WebhookGuard\Jobs\ProcessWebhook` (`ShouldQueue`) on
`config('webhook-guard.queue')`, carrying `(provider, eventId, eventType, payload, handlerClass)`.
The user-defined handler is any container-resolvable class with:

```php
final class WebhookEvent   // DTO passed to the handler
{
    public function __construct(
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?string $eventType,
        public readonly array $payload,
    ) {}
}
```

Handler signature: `public function handle(WebhookEvent $event): void`.

Wrapper behavior: handler returns ⇒ `status = 'processed'`, `processed_at = now`, fire
`WebhookProcessed`. Handler throws `Throwable` ⇒ caught: error log (channel `webhook-guard`),
`status = 'failed'`, `exception` column set, **no rethrow** — the queue records success, so no
retry storm. Redelivery still acks 200 via §8 idempotency. Unknown event types are recorded and
dispatched; filtering is the handler's concern (origin: stored + acked + ignored).

## 10. Events — `WebhookGuard\Events`

Readonly, dispatched via Laravel's event dispatcher.

| event | constructor payload | fired when |
|---|---|---|
| `WebhookReceived` | `provider: string, eventId: string, eventType: ?string, payload: array` | verification passed (every verified request, incl. duplicates) |
| `WebhookProcessed` | `provider: string, eventId: string, eventType: ?string` | wrapper finished handler without throwing |
| `WebhookRejected` | `provider: string, reason: string, statusCode: int` | any 401/400 reject path |

`reason` ∈ {`missing_signature_header`, `invalid_signature`, `stale_timestamp`, `malformed_json`}.

## 11. Versioning + support matrix

- **SemVer:** MAJOR = changes to interface signatures, config keys/defaults, migration schema,
  HTTP statuses or reason codes, event constructor shapes. MINOR = additive (new config keys with
  defaults, new `VerificationStatus` cases, new built-in signers). PATCH = fixes. Pre-1.0 (`0.x`):
  MINOR may break, documented in CHANGELOG. Dropping PHP or Laravel support = MAJOR.
- **Support:** PHP `^8.2` · Laravel `^11.0 | ^12.0`. CI matrix: PHP {8.2, 8.3} × Laravel {11.*, 12.*}
  plus one prefer-lowest job.
- **Origin deltas (integration notes for Slotwise):** the origin contract maps bad signature and
  stale replay to 400 `SIGNATURE_INVALID`; this package pins 401 for signature failures and 400
  for stale/malformed (§7). Origin relies on Stripe retries after handler failure; the package
  catches + logs instead (§9). Origin's 503-on-missing-secret rule is preserved (§7).

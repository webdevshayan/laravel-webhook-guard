# Threat model — laravel-webhook-guard 0.1.0

Backend Composer package, not an app: VerifyWebhookSignature middleware +
guarded controller + idempotency repository + queued wrapper job, running
behind the host's HTTP stack; storage is the host DB, queueing the host
queue. Attack surface = one POST endpoint per route, a log channel, one DB table, one queue. (Reviewed on `sec/review` @ f4571ec.)

## Trust boundaries

1. **Provider → endpoint.** The internet can POST anything; the HMAC-SHA256
   signature over `"{t}.{rawBody}"` IS the authentication — no other gate.
2. **Endpoint → host app.** Past verification everything is app territory:
   the user handler filters/validates the payload itself.
3. **Config → package.** Secrets/tolerance/queue come from host config; a
   missing secret must fail closed (503, §7).

## Attacker capabilities (no secret) — required outcomes, pinned by tests

| capability | outcome | evidence |
|---|---|---|
| forged / tampered signature | 401, zero writes, single `hash_equals` seam | rows 2-4, C-series, `SignatureSeamTest` |
| replayed delivery | 200 `duplicate`, processed exactly once | row 5 |
| stale timestamp | 400; signature compared first (no staleness oracle) | row 6, U3 |
| log injection via crafted `Stripe-Signature` header (newlines/control chars) | 401; rejection log record contains zero attacker bytes (message from config-side strings; context JSON-encoded by the writer) | `LogInjectionTest` |
| oversized body (1 MiB) | bad signature → 401 before any JSON decode; valid signature → 202, linear memory (measured ≈ 8 MiB peak for 1 MiB body, asserted < 64 MiB), no unbounded loop | `OversizedPayloadTest` |
| mass-assignment / aliased + oversized envelope keys | opaque JSON in `payload` column; explicit-column INSERT; no Eloquent model, nothing hydrated from request data | `PayloadHydrationTest` |

## Post-authentication capabilities (signing oracle — trusted side)

A secret holder can mint envelopes whose `id` carries newlines/control
chars or exceeds VARCHAR(191) (> 191 → INSERT fails, 500, no write —
fail-closed robustness note). **Finding (LOW):** the `HANDLER_FAILED`
message embedded the raw event id and exception message, so a signed
newline-bearing id could forge log lines (messages are written raw; only
context arrays are JSON-encoded). **Fixed** on `sec/review` (e2f0e84): both
fields JSON-encoded into the message; pinned by `PostAuthLogInjectionTest`.

## CSRF mechanism (review item e)

The package never touches CSRF middleware. Routes registered via
`WebhookGuardRegistrar`/`WebhookGuard::route()` attach directly to the
Router from a package provider — **not** part of the host's `web` middleware
group, and Laravel applies `ValidateCsrfToken` only inside that group — so
the gathered stack is exactly one layer (`VerifyWebhookSignature:…`): no CSRF
token required, provider POSTs are bare. **Delegated to the app:** an
adopter self-mounting a `WebhookGuardController` subclass inside
`routes/web.php` puts the endpoint back under `ValidateCsrfToken` and must
exclude the URI itself; the package never mutates host middleware config
(asserted by `CsrfPostureTest`).

## Guarantee split

Package guarantees (contract §7): pipeline order (secret → signature →
tolerance → parse), fixed status/reason codes, no writes/dispatch on reject,
exactly-once dispatch per (provider, event_id), fail-closed controller,
503 on unconfigured secret, no retry storm. Delegated: payload validation,
rate limiting, response mapping, secret strength, TLS/proxy, log channel
config, CSRF exclusion for self-mounted routes.

## N/A categories (backend package, JSON API only)

- **CSP/headers/cookies/clickjacking:** bare JSON envelopes to machine
  clients; no HTML, cookies, or sessions emitted by the package.
- **XSS/template injection:** no rendering layer in `src/`.
- **SQL injection:** query-builder `insert`/`update` with parameterized
  arrays only; no `selectRaw`/`DB::raw` (source-asserted).
- **File upload/path traversal:** no file I/O except the host-owned log path.
- **SSRF/outbound requests:** the package makes no network calls.
- **Timing beyond the signature seam:** other branches depend only on config
  values; response codes constant per outcome class.

## Secret scan & dependency audit (this review)

Working tree + full git blob history scanned for
ghp_/gho_/github_pat_/vcp_/eyJ-JWT/whk_/sk-or-/rk_test_/sk_live_/whsec_/AKIA:
only hit is the deliberate test fixture `whsec_51HfixtureSecretForTestsOnly`
(`tests/Support/StripeSignatures.php`). `composer audit`: no advisories
(locked dev deps: laravel/framework v12.78.0, testbench v10.15.1). Note: the
package declares Laravel `^11.0`, whose security-fix window ended 2026-03;
no advisory applies to the locked 12.x resolution.

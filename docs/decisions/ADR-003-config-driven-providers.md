# ADR-003: Config-driven provider map + Signer as the extension point

**Date:** 2026-12-31 · **Status:** Accepted

## Context
The origin hard-wires one provider (Stripe) into one endpoint. The package must add providers
without touching HTTP-layer code, and the fixed facade signature —
`WebhookGuard::route($path, $signer, $job)` — makes the signer class the registration handle.

## Decision
`config('webhook-guard.providers')` maps provider name ⇒ `{signer: class-string<Signer>,
secret: ?string}`. The HTTP layer is provider-agnostic: the middleware resolves the signer from
config, passes `(rawBody, headers, secret, tolerance)`, and consumes the returned
`WebhookVerification` (status + parsed envelope). `route()` resolves the provider name by
scanning the map for the given signer class (absent/ambiguous ⇒ `InvalidArgumentException`).

## Rationale (domain)
- Provider-specific knowledge (header scheme, HMAC construction, timestamp location, event-id
  envelope) is isolated in the Signer; persistence, dispatch and replay are generic. That split
  keeps the security-critical half pure, unit-testable without Laravel, and swappable.
- One global tolerance + queue mirrors the origin's single 5-minute window design and keeps ops
  simple for a small-tenant SaaS (slotwise ADR-004 constraint).

## Consequences
- New provider = one Signer class + one config row; no core edits (open/closed).
- A Signer MUST return `eventId` for `Valid` — envelopes without a usable id are `MalformedBody`.
- Per-provider tolerance/queue, if ever needed, is additive config (SemVer MINOR) — not now.

**Gates:** StripeSigner unit suite (TESTING.md C/U series); `route()` resolution tests; config
publish test (M0).

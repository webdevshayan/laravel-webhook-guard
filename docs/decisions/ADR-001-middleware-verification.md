# ADR-001: Signature verification as middleware, not controller-only

**Date:** 2026-12-31 · **Status:** Accepted

## Context
The extraction origin (slotwise `billing.md`) verifies the Stripe signature inside the webhook
controller before idempotency and queueing. As a package serving multiple providers and possibly
many endpoints, verification must be reusable and impossible to bypass by omission.

## Decision
Verification runs in `VerifyWebhookSignature` middleware, parameterized per endpoint via
`VerifyWebhookSignature::using('stripe', StripeSigner::class)`. The controller base only records
and dispatches; it never sees an unverified request, and throws (fail-closed) if the middleware
did not run.

## Rationale (domain)
- In the origin platform, plan gating flips ONLY on webhooks — plan is never taken from user
  input. An unverified webhook is therefore a privilege-escalation primitive; verification must
  be structurally upstream of all handling, not a convention each controller must remember.
- One middleware = one implementation of the 401/400/503 response mapping, tested once
  (TESTING.md response matrix) instead of per endpoint.
- The middleware consumes the provider-agnostic `WebhookVerification` result, so any Signer
  slots in without HTTP-layer changes.

## Consequences
- Result passes via a request attribute — a small middleware→controller contract to keep pinned.
- Rejections short-circuit before DB writes: no rows, no jobs, no `WebhookReceived`.

**Gates:** Pest feature response matrix (TESTING.md rows 1–8, 11); fail-closed controller test.

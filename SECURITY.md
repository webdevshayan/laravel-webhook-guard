# Security Policy

## Supported versions

| version | supported |
|---|---|
| 0.1.x | yes |

Pre-1.0 releases receive security fixes on the latest minor line only.

## Reporting a vulnerability

Do **not** open a public issue for a suspected vulnerability.

1. Use GitHub's "Report a vulnerability" (Security → Advisories) on
   `webdevshayan/laravel-webhook-guard`, **or**
2. Contact the maintainer through GitHub (`@webdevshayan`) with details kept private.

Include: affected version(s), a minimal reproduction (ideally a failing test), and the
impact you believe it enables. You will get an acknowledgement within 5 business days, an
assessment within 10, and coordinated disclosure — credit given on request.

## Scope notes for reporters

This package is security tooling; high-signal areas are:

- the signature verification path (`src/Signers/*`, `src/Http/Middleware/VerifyWebhookSignature.php`)
  — anything that lets a tampered/stale/replayed request reach processing is critical;
- the constant-time seam (the single `hash_equals` call in `StripeSigner`, pinned by
  `tests/Unit/StripeSignerTest.php` C-series);
- the fail-closed controller (`WebhookGuardController` — unverified requests must never
  reach recording or dispatch);
- idempotency semantics (`WebhookEventRepository` — duplicate detection must remain
  exception-based, without an `exists()` pre-check).

Out of scope: host-app misconfiguration (weak/empty secrets are rejected by design with
503), transport-layer issues, and the versioning choices in `contracts/package.md` §11.

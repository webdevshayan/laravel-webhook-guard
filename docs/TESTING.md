# laravel-webhook-guard — Testing Matrix

Tooling: **Pest** (via `orchestra/testbench`, Laravel 11/12 apps), **PHPStan** level `max` on
`src/` + `config/`, **Pint** (laravel preset, `--test --dirty`), **CI** = Pest + PHPStan + Pint +
`composer validate` on PHP {8.2, 8.3} × Laravel {11.*, 12.*} plus one prefer-lowest job.
A PR is mergeable only with the full matrix green. Behavior rows map 1:1 to
`contracts/package.md` §7 pipeline; unit rows (C/U series) map to §2 signer rules.

## Feature matrix (1:1 with required behaviors)

| # | Required behavior | Pest test | Assertions |
|---|---|---|---|
| 1 | valid sig → dispatch | `valid_signature_dispatches_job` | `Queue::fake` + `Event::fake`; POST fixture-signed → 202 `{"status":"accepted"}`; row `pending`; exactly one `ProcessWebhook` pushed on config queue; `WebhookReceived` dispatched; `WebhookRejected` not |
| 2 | bad sig → 401, no processing | `invalid_signature_returns_401_without_processing` | 401 `invalid_signature`; no row; `Queue::assertNothingPushed`; `WebhookRejected` (reason `invalid_signature`, 401) |
| 3 | tampered body → reject | `tampered_body_is_rejected` | valid signature over body A, send body B → 401 `invalid_signature`; no row; nothing pushed |
| 4 | wrong secret → reject | `wrong_secret_is_rejected` | signed with a different secret → 401 `invalid_signature`; no row; nothing pushed |
| 5 | replay → processed once | `replayed_event_is_processed_once` | first POST → 202 + one push; identical second POST → 200 `{"status":"duplicate"}`; still exactly one push; one `webhook_events` row; no `WebhookProcessed` duplicate after wrapper runs |
| 6 | stale timestamp → reject | `stale_timestamp_is_rejected` | header `t = now - tolerance - 1` → 400 `stale_timestamp`; no row; nothing pushed; `WebhookRejected` (400) |
| 7 | missing header → reject | `missing_signature_header_is_rejected` | 401 `missing_signature_header`; no row; nothing pushed; `WebhookRejected` |
| 8 | malformed JSON → 400 | `malformed_json_returns_400` | valid signature over non-JSON body → 400 `malformed_json`; no row; nothing pushed |
| 9 | job throws → caught + logged, no retry storm | `handler_exception_is_caught_logged_and_not_retried` | handler throws; wrapper `handle()` returns normally (no Throwable escapes = queue sees success = no retry); row `failed`, `exception` set, `processed_at` null; `Log::assertLogged` (channel `webhook-guard`); redelivery of same id → 200, no second push |
| 10 | constant-time compare verified | C-series below (C1–C4) | see "Constant-time assertion strategy" |
| 11 | missing secret → 503, never fake-verify (origin rule) | `unconfigured_secret_returns_503` | `providers.stripe.secret = null` → 503 `signer_unavailable`; error logged; no row; nothing pushed; no `WebhookRejected` |
| 12 | unknown event type → recorded + acked, handler filters (origin rule) | `unknown_event_type_is_recorded_and_acked` | 202; row `pending`; dispatched; handler ignores; wrapper run → `processed` + `WebhookProcessed` |

Fail-closed supplement: `controller_without_middleware_throws` — `WebhookGuardController::handle`
without the verification attribute throws; nothing processed, nothing written (contract §5).

## Unit supplement — StripeSigner (C = constant-time, U = behavior)

| # | Test | Assertions |
|---|---|---|
| C1 | `every_single_byte_mutation_fails_uniformly` | for each byte position of a valid 64-hex-char signature, flip the byte → `verify()` returns `InvalidSignature`; no exception; identical result independent of mismatch position (no content-dependent branching in userland) |
| C2 | `length_variants_fail_without_exception` | truncated, extended, and empty signature strings → `InvalidSignature` (exercises `hash_equals` length handling — no early-exit path) |
| C3 | `valid_signature_verifies` | fixture-signed request (test computes HMAC-SHA256 of `"{t}.{rawBody}"` with a known secret) → `Valid` with `eventId`/`eventType`/`payload` extracted |
| C4 | `signature_comparison_uses_hash_equals_exclusively` | source assertion on `src/Signers/StripeSigner.php`: exactly one `hash_equals(` call and no `===`/`==`/`strcmp` comparison of computed vs provided signature — pins the single constant-time seam |
| U1 | `timestamp_boundary_respects_tolerance` | `t = now` and `t = now - tolerance` → `Valid`; `t = now - tolerance - 1` → `StaleTimestamp` |
| U2 | `unparsable_signature_header_is_invalid` | header not matching `t=…,v1=…` → `InvalidSignature` |
| U3 | `signature_compared_before_tolerance` | tampered body with stale timestamp → `InvalidSignature` (not `StaleTimestamp`) — tampering must not learn staleness |
| U4 | `envelope_without_event_id_is_malformed` | valid signature over `{"type":"…"}` (no `id`) → `MalformedBody` |

## Constant-time assertion strategy (row 10, expanded)

The constant-time guarantee is delegated to PHP's `hash_equals` (C-level, length-safe,
documented constant-time). Userland can only regress by bypassing it, so the suite pins the
seam and the behavior rather than measuring time:

1. **C4 (structural):** the only signature comparison in `StripeSigner` is the single
   `hash_equals` call — asserted by source inspection in CI. Any regression off that path
   (`===`, `strcmp`, manual early-exit) fails the build deterministically.
2. **C1/C2 (behavioral):** every single-byte mutation and every length variant of a valid
   signature yields the identical `InvalidSignature` result with no exception — no
   content-dependent branching, no length short-circuit in package code.
3. **Timing distributions are deliberately NOT asserted in CI** (inherently flaky in shared
   runners); C4 + C1/C2 give a deterministic equivalent by construction.

## Gate wiring

- Rows 1–8, 11 → M2 gate; C/U series → M1 gate; row 5, 9, 12 → M5 gate; row 6 + U1 → M4 gate;
  fail-closed supplement → M2 gate; facade e2e → M6 gate (reuses row 1 through the
  facade-registered route).
- CI fails if any documented row has no corresponding passing test; the matrix above is the
  checklist reviewed at M7 before tagging `v0.1.0`.

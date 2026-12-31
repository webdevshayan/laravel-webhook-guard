# SHIP_NOTES — build-environment caveats and decisions

Notes for maintainers about how v0.1.0 was built and verified, and the
platform-specific workarounds that future releases may want to revisit.

## Composer / PHP platform caveats

- **Static PHP CLI (no root, no docker):** the build sandbox runs a static PHP 8.3.32
  CLI (`/tmp/php-bin/php`) with no bare `php` on PATH; vendor binaries are invoked as
  `php vendor/bin/pest` etc. through that interpreter. Composer 2.11.4 via phar with
  `HOME=/home/z COMPOSER_HOME=/home/z/.composer`.
- **PHPStan memory:** the static CLI defaults to `memory_limit=128M`, which PHPStan's
  parallel workers exhaust on this dependency tree. PHPStan runs use
  `--memory-limit=512M` (pinned in the CI quality job for parity).
- **Composer advisory blocking (composer >= 2.11):** `composer update` refuses versions
  with open advisories by default. Laravel 11.x is past its security-fix window, so every
  11.x resolution is blocked — including the prefer-lowest leg (framework 11.0.x). CI
  install steps use `--no-blocking` deliberately: the matrix must install EOL'd framework
  lines for compatibility testing; CVE monitoring is a separate concern. With blocking on,
  the Laravel 12 leg resolves without advisories.
- **Pest plugin:** `composer.json` declares `allow-plugins.pestphp/pest-plugin: true`
  so `composer install` is non-interactive for adopters and CI.

## Verified matrix (real runs)

| leg | versions | result |
|---|---|---|
| default (Laravel 12) | framework 12.78.0, testbench 10.15.1, pest 3.8.7, PHP 8.3 | 37 passed |
| Laravel 11 leg | framework 11.57.2, testbench 9.21.0, pest 3.8.7, PHP 8.3 | 37 passed |
| prefer-lowest | framework 11.0.3, testbench 9.0.0, pest 2.27.0, PHP 8.3 | 37 passed |

PHP 8.2 legs (and the remaining matrix cells) run in CI via `shivammathur/setup-php`; they
could not be exercised in the sandbox (only the 8.3 static CLI is available). The suite
runs unchanged on Pest 2 and Pest 3.

## Deliberate decisions (not deviations, but worth stating)

- **Commit order M1 → M3 → M5-pieces → M2:** the controller (M2) records through the
  repository and dispatches the wrapper job, so those classes must exist before the M2
  commit is self-consistent. Milestone scope and gates are unchanged; only the commit
  order is dependency-driven.
- **Middleware mounting:** Laravel 12 string-casts route middleware entries, so
  `VerifyWebhookSignature` implements `Stringable` — `::using(provider, signer)` objects
  serialize to `Class:provider,signer` and re-resolve with parameters. This keeps the
  contract §4/§6 mount syntax (`->middleware(VerifyWebhookSignature::using(...))`)
  working verbatim. Constraint documented: provider names and signer class-strings must
  not contain `,` or `:`.
- **Table name is a constant, not config:** contract §1 pins the config keys
  (providers/tolerance/queue) and §8 pins the table name `webhook_events`; the config key
  `table` mentioned in the build brief does not exist per the contract (the single source
  of truth) and was not added.
- **`WebhookEventRepository::record` carries `$eventType`:** plan.md M3 fixes this
  signature; contract §8 defines no `event_type` column (the persisted envelope contains
  it), so the parameter is accepted and documented rather than stored.
- **Facade route is class-based:** `RouteWebhookController` reads provider/handler from
  route defaults instead of a closure so `php artisan route:cache` keeps working.

## Testing matrix traceability

Every `docs/TESTING.md` row maps to a named test: rows 1–4, 7, 8, 11 + fail-closed in
`tests/Feature/VerificationMiddlewareTest.php`; row 5, 9, 12 + DTO in
`tests/Feature/ProcessingTest.php`; row 6 + overrides in
`tests/Feature/ReplayProtectionTest.php`; C/U series in
`tests/Unit/StripeSignerTest.php`; M0/M3/M6 gates in `PackageBootTest`,
`IdempotencyTest`, `FacadeRouteTest`.

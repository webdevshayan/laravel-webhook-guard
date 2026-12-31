# Contributing to laravel-webhook-guard

Thanks for considering a contribution. This package is security tooling, so the bar for
correctness is high: every change ships with tests, and the static-analysis gate is strict.

## Development setup

- PHP `>= 8.2` (CI runs 8.2 and 8.3; Laravel `^11.0|^12.0` via `orchestra/testbench` `^9.0|^10.0`).
- Composer 2.x.

```bash
composer install
vendor/bin/pest                                        # full suite (tests/Unit + tests/Feature + tests/Security)
vendor/bin/phpstan analyse --memory-limit=512M         # level: max — zero errors required
vendor/bin/pint --test                                 # PSR-12 + repo rules (pint.json)
composer validate --strict
composer audit
```

The exact behavior matrix each test maps to lives in `docs/TESTING.md`; the public API
contract is `contracts/package.md`.

## Branches and pull requests

- Branch from `main`; keep PRs scoped to one concern.
- Conventional Commits subjects (`feat:`, `fix:`, `test:`, `docs:`, `refactor:`, `style:`),
  with `(refs #N)` for tracked issues.
- A PR is mergeable when CI is green: the Pest matrix (PHP 8.2/8.3 × testbench ^9.0/^10.0
  plus one prefer-lowest leg) and the quality job (PHPStan `max`, Pint, `composer validate
  --strict`). Tests are required for behavior changes; PHPStan `max` with zero errors is
  non-negotiable.
- Security-relevant changes (verification path, signer seam, idempotency writes, logging of
  request-derived data) must update `docs/THREAT-MODEL.md` and add/adjust tests in
  `tests/Security/`.

## Security issues

Do **not** open a public issue for a suspected vulnerability. Follow the private reporting
path in `SECURITY.md` (GitHub security advisory or direct maintainer contact).

## Releases

Maintainer-only; the runbook is `PUBLISH.md` (SemVer per `contracts/package.md` §11,
CHANGELOG entry, tag, Packagist submission). Pre-1.0 MINOR releases may break API —
documented in `CHANGELOG.md`.

## License

By contributing you agree your contributions are licensed under the MIT license of this
repository.

# Publishing to Packagist (maintainer runbook)

This document is for the maintainer. The package has **not** been published as part of this
build — do not publish without a deliberate release decision.

## Prerequisites

1. Packagist account with publish rights for `webdevshayan` (https://packagist.org).
2. The GitHub repo `webdevshayan/laravel-webhook-guard` is public, `main` is green on CI.
3. `composer.json` sanity: `composer validate --strict` passes locally.

## Steps

1. **Tag the release** (SemVer per `contracts/package.md` §11; first release `v0.1.0`):

   ```bash
   git checkout main
   git pull
   git tag -a v0.1.0 -m "laravel-webhook-guard 0.1.0"
   git push origin v0.1.0
   ```

2. **Submit to Packagist** (first time only):
   - https://packagist.org/packages/submit
   - Repository URL: `https://github.com/webdevshayan/laravel-webhook-guard`
   - Packagist reads `composer.json` — name, description, license, autoload and the
     `laravel` extra (provider auto-discovery + `WebhookGuard` alias) must be correct.

3. **Enable the update webhook** on the GitHub repo (Settings → Webhooks →
   Packagist hook) so future tags publish automatically. Verify the hook's recent
   deliveries after the next push.

4. **Verify** the listing: `composer show webdevshayan/laravel-webhook-guard` from a
   scratch app, or `composer require webdevshayan/laravel-webhook-guard` in a Laravel 11
   and a Laravel 12 app; run the quickstart from the README against a real (or
   `ngrok`-tunneled) Stripe CLI webhook.

5. **Security posture after publish:** watch the `webhook-guard` log channel in the
   adopting app; review `SECURITY.md` before accepting vulnerability reports.

## Post-publish checklist

- [ ] Packagist page shows the correct license (MIT) and `php: ^8.2` constraint.
- [ ] `vendor:publish` tags (`webhook-guard-config`, `webhook-guard-migrations`) work
      from the Packagist-installed copy.
- [ ] CHANGELOG entry exists for the published version.
- [ ] The README quickstart was executed against the published version.

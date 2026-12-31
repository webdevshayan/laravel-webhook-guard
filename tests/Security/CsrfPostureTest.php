<?php

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Facades\WebhookGuard;
use WebhookGuard\Jobs\ProcessWebhook;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;
use WebhookGuard\Tests\Support\TestHandler;

beforeEach(function () {
    $this->configureWebhookGuard();
    Queue::fake();
});

/**
 * SECURITY REVIEW (e) — CSRF posture. Webhook endpoints must work without
 * CSRF tokens: Stripe POSTs bare requests. The package's routes are
 * registered directly on the Router by WebhookGuardRegistrar, outside the
 * host app's `web` middleware group — and ValidateCsrfToken lives only in
 * that group — so no CSRF layer ever wraps these endpoints. Mechanism is
 * asserted structurally and behaviorally (see docs/THREAT-MODEL.md).
 *
 * An adopting app that self-mounts a WebhookGuardController subclass inside
 * routes/web.php puts the endpoint back under ValidateCsrfToken and must
 * exclude the URI itself (bootstrap/app.php `$middleware->validateCsrfTokens
 * (except: ...)`); the package cannot and must not disable CSRF globally.
 */
test('facade_route_accepts_tokenless_post_and_processes_it', function () {
    WebhookGuard::route('/webhooks/facade-csrf', StripeSigner::class, TestHandler::class);

    $body = StripeSignatures::body();

    // No CSRF token, no session cookie — a bare provider POST must be
    // processed, not answered with 419 TokenMismatch.
    $response = $this->postSigned('/webhooks/facade-csrf', $body, StripeSignatures::header($body));

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);
    $this->assertDatabaseCount('webhook_events', 1);
    Queue::assertPushed(ProcessWebhook::class, 1);
});

test('facade_route_middleware_stack_contains_no_csrf_layer', function () {
    $route = WebhookGuard::route('/webhooks/facade-csrf-stack', StripeSigner::class, TestHandler::class);

    $gathered = $route->gatherMiddleware();

    expect($gathered)->toHaveCount(1);
    expect($gathered[0])->toBe('WebhookGuard\Http\Middleware\VerifyWebhookSignature:stripe,WebhookGuard\Signers\StripeSigner');
    expect(json_encode($gathered))->not->toContain('Csrf');
});

/**
 * SECURITY REVIEW (e, source assertion) — the package never touches the
 * host's CSRF configuration: it neither references ValidateCsrfToken nor
 * mutates middleware groups. CSRF ownership stays entirely with the host
 * app's route placement (documented boundary, THREAT-MODEL.md).
 */
test('csrf_enforcement_is_host_app_owned_not_package_owned', function () {
    expect(class_exists(ValidateCsrfToken::class))->toBeTrue();

    $src = '';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $src .= (string) file_get_contents($file->getPathname());
        }
    }

    expect(substr_count($src, 'Csrf'))->toBe(0);
    expect(substr_count($src, 'validateCsrfTokens'))->toBe(0);
});

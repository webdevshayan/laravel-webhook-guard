<?php

namespace WebhookGuard;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use WebhookGuard\Contracts\Signer;
use WebhookGuard\Http\Controllers\RouteWebhookController;
use WebhookGuard\Http\Middleware\VerifyWebhookSignature;

/**
 * Registers guarded endpoints (contract §6). The provider name is resolved by
 * scanning config('webhook-guard.providers') for the signer class — absent or
 * ambiguous mappings throw `InvalidArgumentException` at registration time,
 * never at request time (ADR-003).
 */
final class WebhookGuardRegistrar
{
    /** Router-injected so guarded routes join the host's route collection. */
    public function __construct(private readonly Router $router) {}

    /**
     * Register `POST $path` guarded by the provider's signer, dispatching $job.
     * Returns the `Route` for further `->name()` / `->middleware()` calls.
     *
     * @param  class-string<Signer>  $signer
     * @param  class-string  $job  handler class (contract §9)
     */
    public function route(string $path, string $signer, string $job): Route
    {
        $provider = $this->providerFor($signer);

        return $this->router->post($path, [RouteWebhookController::class, 'handle'])
            ->defaults(RouteWebhookController::PROVIDER_KEY, $provider)
            ->defaults(RouteWebhookController::HANDLER_KEY, $job)
            ->middleware(VerifyWebhookSignature::using($provider, $signer));
    }

    private function providerFor(string $signer): string
    {
        $providers = config('webhook-guard.providers');
        $matches = [];

        foreach (is_array($providers) ? $providers : [] as $name => $settings) {
            if (is_array($settings) && ($settings['signer'] ?? null) === $signer) {
                $matches[] = (string) $name;
            }
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        throw new InvalidArgumentException(sprintf(
            'WebhookGuard: signer %s is %s in config("webhook-guard.providers") — map it to exactly one provider.',
            $signer,
            $matches === [] ? 'not mapped' : 'mapped more than once',
        ));
    }
}

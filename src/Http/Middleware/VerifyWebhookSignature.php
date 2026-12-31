<?php

namespace WebhookGuard\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Stringable;
use WebhookGuard\Contracts\Signer;
use WebhookGuard\Contracts\VerificationStatus;
use WebhookGuard\Contracts\WebhookVerification;
use WebhookGuard\Events\WebhookRejected;
use WebhookGuard\Support\WebhookGuardLog;

/**
 * Signature verification middleware (contract §4). Pipeline order is fixed:
 * secret check → signature compare → timestamp tolerance → JSON parse
 * (contract §7). `Valid` binds {@see WebhookVerification} as the
 * `webhook-guard.verification` request attribute and continues; any other
 * status returns the contract §7 JSON error, fires {@see WebhookRejected}
 * and short-circuits. A missing provider secret is a configuration error:
 * 503 without fake-verifying, no event (origin rule).
 *
 * Mount with `VerifyWebhookSignature::using(provider, signer)` (ADR-001).
 * Laravel casts route middleware entries to strings, so the instance
 * stringifies to `Class:provider,signer` and is re-resolved with parameters —
 * provider names and signer class-strings must therefore not contain `,` or `:`.
 */
final class VerifyWebhookSignature implements Stringable
{
    /** Request attribute carrying the verification result to the controller. */
    public const ATTRIBUTE = 'webhook-guard.verification';

    /** Replay window fallback for a missing/non-numeric config value (contract §1 default). */
    private const DEFAULT_TOLERANCE = 300;

    /** Di-parametrized form; the route string form resolves through {@see using()}. */
    public function __construct(
        private readonly string $provider = '',
        private readonly string $signer = '',
    ) {}

    /** Parameterized instance for per-endpoint mounting (contract §4). */
    public static function using(string $provider, string $signer): self
    {
        return new self($provider, $signer);
    }

    /** Route middleware form: `Class:provider,signer` (see class docblock). */
    public function __toString(): string
    {
        return self::class.':'.$this->provider.','.$this->signer;
    }

    /**
     * Fixed pipeline (contract §7): missing secret → 503 fail-closed; else
     * delegate to the signer — `Valid` binds the verification attribute and
     * continues, any other status returns the §7 JSON error, fires
     * `WebhookRejected`, logs the reason code and short-circuits.
     */
    public function handle(Request $request, Closure $next, ?string $provider = null, ?string $signer = null): mixed
    {
        $provider ??= $this->provider;
        $signer ??= $this->signer;

        $secret = $this->secret($provider);

        if ($secret === null) {
            return $this->signerUnavailable($provider);
        }

        $verification = $this->signer($signer)->verify(
            $this->rawBody($request),
            $this->headers($request),
            $secret,
            $this->tolerance(),
        );

        if ($verification->status === VerificationStatus::Valid) {
            $request->attributes->set(self::ATTRIBUTE, $verification);

            return $next($request);
        }

        return $this->reject($verification, $provider, $signer);
    }

    /** Null/absent/empty secret is a config error — never fake-verify. */
    private function secret(string $provider): ?string
    {
        $providers = config('webhook-guard.providers');
        $config = is_array($providers) ? ($providers[$provider] ?? null) : null;
        $secret = is_array($config) ? ($config['secret'] ?? null) : null;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private function signer(string $signer): Signer
    {
        $resolved = app($signer);

        if (! $resolved instanceof Signer) {
            throw new RuntimeException(sprintf(
                'WebhookGuard: signer %s must implement %s.',
                $signer,
                Signer::class,
            ));
        }

        return $resolved;
    }

    /**
     * Fixed status/reason/log mapping — response codes are not configurable (§7).
     *
     * @return array{status: int, reason: string, log: string}
     */
    private function responseFor(VerificationStatus $status): array
    {
        return match ($status) {
            VerificationStatus::MissingHeader => ['status' => 401, 'reason' => 'missing_signature_header', 'log' => 'SIGNATURE_REJECTED'],
            VerificationStatus::InvalidSignature => ['status' => 401, 'reason' => 'invalid_signature', 'log' => 'SIGNATURE_REJECTED'],
            VerificationStatus::StaleTimestamp => ['status' => 400, 'reason' => 'stale_timestamp', 'log' => 'REPLAY_REJECTED'],
            VerificationStatus::MalformedBody => ['status' => 400, 'reason' => 'malformed_json', 'log' => 'PAYLOAD_REJECTED'],
            VerificationStatus::Valid => throw new RuntimeException('WebhookGuard: valid requests never take the rejection path.'),
        };
    }

    private function reject(WebhookVerification $verification, string $provider, string $signer): JsonResponse
    {
        $response = $this->responseFor($verification->status);

        event(new WebhookRejected($provider, $response['reason'], $response['status']));

        WebhookGuardLog::error($response['log'], sprintf(
            'webhook-guard: rejected %s delivery for provider %s (signer %s).',
            $response['reason'],
            $provider,
            $signer,
        ), ['provider' => $provider, 'reason' => $response['reason']]);

        return new JsonResponse(['error' => ['code' => $response['reason']]], $response['status']);
    }

    private function signerUnavailable(string $provider): JsonResponse
    {
        WebhookGuardLog::error('SIGNER_UNAVAILABLE', sprintf(
            'webhook-guard: no secret configured for provider %s — refusing to verify (a config error must never fake-verify).',
            $provider,
        ), ['provider' => $provider]);

        return new JsonResponse(['error' => ['code' => 'signer_unavailable']], 503);
    }

    private function tolerance(): int
    {
        // A misconfigured (non-numeric) tolerance falls back to the contract
        // default instead of casting garbage to 0, which would reject every
        // delivery (contract §1: int, default 300).
        $tolerance = config('webhook-guard.tolerance', self::DEFAULT_TOLERANCE);

        return max(0, is_numeric($tolerance) ? (int) $tolerance : self::DEFAULT_TOLERANCE);
    }

    private function rawBody(Request $request): string
    {
        return $request->getContent();
    }

    /**
     * @return array<string, string> Lowercase header name => first value (contract §2).
     */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $value = $values[0] ?? null;

            if (is_string($value)) {
                $headers[strtolower($name)] = $value;
            }
        }

        return $headers;
    }
}

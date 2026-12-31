<?php

namespace WebhookGuard\Support;

use Illuminate\Support\Facades\Log;

/**
 * Package logging seam (contract §9): every error goes to the
 * `webhook-guard` channel with a bracketed origin code, e.g. REPLAY_REJECTED.
 * The service provider registers the channel when the app does not.
 */
final class WebhookGuardLog
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function error(string $code, string $message, array $context = []): void
    {
        Log::channel('webhook-guard')->error(sprintf('[%s] %s', $code, $message), $context);
    }
}

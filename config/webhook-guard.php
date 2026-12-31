<?php

// Webhook verification configuration (contract §1).
// Publish with: php artisan vendor:publish --tag=webhook-guard-config

return [

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Each webhook provider maps a name to its signer class and shared secret.
    | A null/absent secret is a configuration error: the package refuses to
    | verify (HTTP 503) rather than trusting an unverified request.
    |
    */

    'providers' => [
        // 'stripe' => [
        //     'signer' => \WebhookGuard\Signers\StripeSigner::class,
        //     'secret' => env('STRIPE_WEBHOOK_SECRET'),
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tolerance
    |--------------------------------------------------------------------------
    |
    | Replay window in seconds. A signed header timestamp outside
    | `now ± tolerance` is rejected (HTTP 400, code `stale_timestamp`).
    | Origin contract: 5 minutes.
    |
    */

    'tolerance' => (int) env('WEBHOOK_GUARD_TOLERANCE', 300),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Queue name for the internal ProcessWebhook wrapper job.
    | null = the Laravel default queue.
    |
    */

    'queue' => env('WEBHOOK_GUARD_QUEUE'),

];

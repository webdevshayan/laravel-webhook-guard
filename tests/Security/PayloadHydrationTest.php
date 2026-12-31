<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use WebhookGuard\Tests\Support\StripeSignatures;

beforeEach(function () {
    $this->wireSignedStripeRoute();
    $this->configureWebhookGuard();
    Queue::fake();
});

/**
 * SECURITY REVIEW (d) — mass-assignment-style payload. A signed envelope
 * whose keys collide with `webhook_events` column names (provider, event_id,
 * status, exception, processed_at, created_at, …) must never be hydrated
 * into the row: the repository INSERTs an explicit column list and the
 * envelope lands verbatim in the opaque JSON payload column. Includes an
 * oversized attacker-chosen key name to prove nothing is interpreted.
 */
test('column_named_payload_keys_never_hydrate_into_the_row', function () {
    $payload = [
        'id' => 'evt_mass-assign-0001',
        'type' => 'invoice.paid',
        'provider' => 'attacker-provider',
        'event_id' => 'attacker-event-id',
        'status' => 'processed',
        'exception' => 'erased-by-attacker',
        'processed_at' => '1999-01-01 00:00:00',
        'created_at' => '1999-01-01 00:00:00',
        'updated_at' => '1999-01-01 00:00:00',
        str_repeat('k', 1024) => str_repeat('v', 512),
        'data' => ['object' => ['nested' => ['deep' => ['leaf' => 'x']]]],
    ];
    $body = (string) json_encode($payload);

    $response = $this->postSigned('/webhooks/stripe', $body, StripeSignatures::header($body));

    $response->assertStatus(202);
    $response->assertExactJson(['status' => 'accepted']);

    $row = DB::table('webhook_events')->first();

    expect($row->provider)->toBe('stripe');
    expect($row->event_id)->toBe('evt_mass-assign-0001');
    expect($row->status)->toBe('pending');
    expect($row->exception)->toBeNull();
    expect($row->processed_at)->toBeNull();
    expect(json_decode((string) $row->payload, true))->toBe($payload);
});

/**
 * SECURITY REVIEW (d, source assertion) — the package has no Eloquent model
 * anywhere: persistence goes through the query builder with explicit column
 * arrays only, so request-controlled data can never be mass-assigned or
 * hydrated into a guarded schema. (TESTING.md gates the schema separately.)
 */
test('package_persists_via_query_builder_with_no_eloquent_hydration_surface', function () {
    $all = '';

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $all .= (string) file_get_contents($file->getPathname());
        }
    }

    expect(substr_count($all, 'extends Model'))->toBe(0);
    expect(substr_count($all, '::firstOrCreate('))->toBe(0);
    expect(substr_count($all, '::create('))->toBe(0);
    expect(substr_count($all, '::updateOrCreate('))->toBe(0);
    expect(substr_count($all, 'selectRaw'))->toBe(0);
    expect(substr_count($all, 'DB::raw'))->toBe(0);
});

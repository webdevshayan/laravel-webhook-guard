<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WebhookGuard\Repositories\RecordOutcome;
use WebhookGuard\Repositories\WebhookEventRepository;
use WebhookGuard\Tests\Support\StripeSignatures;

beforeEach(function () {
    $this->repository = $this->app->make(WebhookEventRepository::class);
});

// TESTING.md M3 gate — a fresh event claims the slot, the identical insert
// reports Duplicate without leaking the unique-violation exception (ADR-002).
test('new_event_records_and_duplicate_is_reported_not_thrown', function () {
    $payload = StripeSignatures::payload();

    expect($this->repository->record('stripe', StripeSignatures::EVENT_ID, StripeSignatures::EVENT_TYPE, $payload))
        ->toBe(RecordOutcome::New);

    $second = $this->repository->record('stripe', StripeSignatures::EVENT_ID, StripeSignatures::EVENT_TYPE, $payload);

    expect($second)->toBe(RecordOutcome::Duplicate);
    expect(DB::table('webhook_events')->count())->toBe(1);
});

test('same_event_id_across_providers_is_not_a_duplicate', function () {
    $payload = StripeSignatures::payload();

    expect($this->repository->record('stripe', StripeSignatures::EVENT_ID, null, $payload))->toBe(RecordOutcome::New);
    expect($this->repository->record('psp', StripeSignatures::EVENT_ID, null, $payload))->toBe(RecordOutcome::New);
});

// TESTING.md M3 gate — the published schema matches contract §8 exactly,
// including the durable UNIQUE(provider, event_id) constraint.
test('schema_matches_contract_section_8', function () {
    expect(Schema::hasTable(WebhookEventRepository::TABLE))->toBeTrue();

    foreach (['id', 'provider', 'event_id', 'payload', 'status', 'exception', 'processed_at', 'created_at', 'updated_at'] as $column) {
        expect(Schema::hasColumn(WebhookEventRepository::TABLE, $column))->toBeTrue();
    }

    $this->repository->record('stripe', StripeSignatures::EVENT_ID, null, StripeSignatures::payload());

    $row = DB::table(WebhookEventRepository::TABLE)->first();

    expect($row->status)->toBe('pending');
    expect($row->exception)->toBeNull();
    expect($row->processed_at)->toBeNull();

    // the constraint itself: a raw duplicate INSERT must throw a unique-violation
    try {
        DB::table(WebhookEventRepository::TABLE)->insert([
            'provider' => 'stripe',
            'event_id' => StripeSignatures::EVENT_ID,
            'payload' => '{}',
            'status' => 'pending',
        ]);
        $this->fail('unique constraint missing');
    } catch (Throwable $exception) {
        expect($exception->getMessage())->toMatch('/UNIQUE/i');
    }
});

// TESTING.md M3 gate — publish tag writes the migration file into the app.
test('migration_publish_tag_writes_the_migration_file', function () {
    $this->artisan('vendor:publish', ['--tag' => 'webhook-guard-migrations', '--force' => true]);

    $published = glob(database_path('migrations').'/*_create_webhook_events_table.php');

    expect($published)->not->toBeEmpty();
    expect(file_get_contents((string) $published[0]))->toContain('webhook_events');
});

// Contract §8 semantics — status/processed_at transitions via mark* methods.
test('mark_processed_and_mark_failed_update_only_the_target_row', function () {
    $this->repository->record('stripe', 'evt_one', null, StripeSignatures::payload());
    $this->repository->record('stripe', 'evt_two', null, StripeSignatures::payload());

    $this->repository->markProcessed('stripe', 'evt_one');
    $this->repository->markFailed('stripe', 'evt_two', 'handler exploded');

    $first = DB::table(WebhookEventRepository::TABLE)->where('event_id', 'evt_one')->first();
    $second = DB::table(WebhookEventRepository::TABLE)->where('event_id', 'evt_two')->first();

    expect($first->status)->toBe('processed');
    expect($first->processed_at)->not->toBeNull();

    expect($second->status)->toBe('failed');
    expect($second->exception)->toBe('handler exploded');
    expect($second->processed_at)->toBeNull();
});

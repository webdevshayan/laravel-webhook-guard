<?php

test('provider_boots_and_merges_contract_defaults', function () {
    expect(config('webhook-guard.tolerance'))->toBe(300);
    expect(config('webhook-guard.providers'))->toBe([]);
    expect(config('webhook-guard.queue'))->toBeNull();
});

test('vendor_publish_writes_config_and_migration_files', function () {
    $this->artisan('vendor:publish', ['--tag' => 'webhook-guard-config', '--force' => true]);
    $this->artisan('vendor:publish', ['--tag' => 'webhook-guard-migrations', '--force' => true]);

    expect(is_file(config_path('webhook-guard.php')))->toBeTrue();
    expect(glob(database_path('migrations').'/*_create_webhook_events_table.php'))->not->toBeEmpty();
});

test('webhook_guard_log_channel_is_registered', function () {
    expect(config('logging.channels.webhook-guard'))->not->toBeNull();
});

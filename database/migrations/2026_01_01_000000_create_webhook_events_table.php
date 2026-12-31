<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Idempotency table `webhook_events` (contract §8). UNIQUE(provider, event_id)
 * is the durable deduplication primitive (ADR-002): recording is an INSERT and
 * a caught unique-constraint violation means "duplicate, already recorded".
 * Column types are portable across sqlite, pgsql and mysql.
 */
return new class extends Migration
{
    /** Create the webhook_events table. */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('provider', 32);
            $table->string('event_id', 191);
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->text('exception')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });
    }

    /** Drop the webhook_events table. */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};

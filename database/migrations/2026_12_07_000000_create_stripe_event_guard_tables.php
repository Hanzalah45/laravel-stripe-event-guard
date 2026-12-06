<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('stripe-event-guard.connection');
    }

    public function up(): void
    {
        Schema::create(config('stripe-event-guard.events_table', 'stripe_guard_events'), function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('type')->index();
            $table->string('object_id')->nullable()->index();
            $table->unsignedBigInteger('event_created');
            $table->string('status', 20)->index();
            $table->string('source', 20)->default('webhook');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create(config('stripe-event-guard.objects_table', 'stripe_guard_objects'), function (Blueprint $table) {
            $table->string('object_id')->primary();
            $table->unsignedBigInteger('last_event_created');
            $table->string('last_event_id');
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('stripe-event-guard.objects_table', 'stripe_guard_objects'));
        Schema::dropIfExists(config('stripe-event-guard.events_table', 'stripe_guard_events'));
    }
};

<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = Booking::tableName();

        Schema::create($prefix.'_event_types', function (Blueprint $table) {
            $table->id();
            $table->string('handle', 64)->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedSmallInteger('buffer_before_minutes')->default(0);
            $table->unsignedSmallInteger('buffer_after_minutes')->default(0);
            $table->unsignedInteger('min_notice_minutes')->default(0);
            $table->unsignedSmallInteger('max_days_ahead')->default(60);
            $table->unsignedSmallInteger('slot_interval_minutes')->nullable();
            $table->unsignedSmallInteger('daily_limit')->nullable();
            $table->boolean('requires_confirmation')->default(false);
            $table->string('location_type', 16)->default('link');
            $table->string('location_value')->nullable();
            $table->unsignedInteger('price_cents')->nullable();
            $table->char('currency', 3)->default('EUR');
            $table->unsignedSmallInteger('cancel_cutoff_hours')->default(24);
            $table->unsignedInteger('reminder_minutes_before')->nullable();
            $table->json('questions')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create($prefix.'_schedule', function (Blueprint $table) {
            $table->id();
            $table->string('timezone', 64)->default('Europe/Berlin');
            $table->json('weekly');
            $table->timestamps();
        });

        Schema::create($prefix.'_overrides', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->json('ranges');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'_blocks', function (Blueprint $table) {
            $table->id();
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at');
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::table($prefix, function (Blueprint $table) {
            $table->unsignedBigInteger('event_type_id')->nullable()->index();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('hold_expires_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        $prefix = Booking::tableName();

        if (Schema::hasTable($prefix)) {
            Schema::table($prefix, function (Blueprint $table) {
                $table->dropIndex(['event_type_id']);
                $table->dropUnique(['token_hash']);
                $table->dropColumn(['event_type_id', 'token_hash', 'hold_expires_at', 'reminder_sent_at']);
            });
        }

        foreach (['_blocks', '_overrides', '_schedule', '_event_types'] as $suffix) {
            Schema::dropIfExists($prefix.$suffix);
        }
    }
};

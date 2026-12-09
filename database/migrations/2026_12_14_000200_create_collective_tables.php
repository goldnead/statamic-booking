<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Welle 2, Ticket W2-5: collective appointments. One guest, several hosts, only times when all required hosts are
 * free. `_event_type_hosts` says who takes part in a type, `_booking_hosts` who sits in a booking (the booking's own
 * `host_id` is the organiser).
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = Booking::tableName();

        Schema::create($prefix.'_event_type_hosts', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('event_type_id');
            $table->unsignedBigInteger('host_id')->index();
            // A host that is not required joins when free and is left out otherwise.
            $table->boolean('required')->default(true);
            $table->timestamps();

            $table->unique(['event_type_id', 'host_id'], $prefix.'_event_type_hosts_unique');
        });

        Schema::create($prefix.'_booking_hosts', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('host_id')->index();
            $table->timestamps();

            $table->unique(['booking_id', 'host_id'], $prefix.'_booking_hosts_unique');
        });
    }

    public function down(): void
    {
        $prefix = Booking::tableName();

        Schema::dropIfExists($prefix.'_booking_hosts');
        Schema::dropIfExists($prefix.'_event_type_hosts');
    }
};

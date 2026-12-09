<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Welle 2, Ticket W2-3: group appointments. A session is the one shared row of a group appointment; each guest is
 * still one booking row (mail, token, payment and cancellation stay per guest) that points at it by `session_id`.
 * Existing bookings get no session: `session_id` NULL means a single appointment.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = Booking::tableName();

        Schema::table($prefix.'_event_types', function (Blueprint $table) {
            // single | group | collective
            $table->string('kind', 16)->default('single');
            // Seats of a group appointment (2 to 500); null for the other kinds.
            $table->unsignedSmallInteger('capacity')->nullable();
        });

        Schema::create($prefix.'_sessions', function (Blueprint $table) use ($prefix) {
            $table->id();
            $table->unsignedBigInteger('event_type_id');
            $table->unsignedBigInteger('host_id');
            $table->dateTime('starts_at');
            // Fixed when the session opens, so changing the event type later does not change a session that has guests.
            $table->unsignedSmallInteger('capacity');
            // open | cancelled
            $table->string('status', 16)->default('open');
            $table->timestamps();

            // The database itself allows one session per type, host and start: two parallel first guests cannot open two.
            $table->unique(['event_type_id', 'host_id', 'starts_at'], $prefix.'_sessions_slot_unique');
        });

        Schema::table($prefix, function (Blueprint $table) {
            $table->unsignedBigInteger('session_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        $prefix = Booking::tableName();

        if (Schema::hasColumn($prefix, 'session_id')) {
            Schema::table($prefix, function (Blueprint $table) {
                $table->dropIndex(['session_id']);
                $table->dropColumn('session_id');
            });
        }

        Schema::dropIfExists($prefix.'_sessions');

        Schema::table($prefix.'_event_types', function (Blueprint $table) {
            $table->dropColumn(['kind', 'capacity']);
        });
    }
};

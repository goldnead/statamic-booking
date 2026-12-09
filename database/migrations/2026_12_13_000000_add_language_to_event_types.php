<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Booking::tableName().'_event_types', function (Blueprint $table) {
            // "de", "en", ... Null reads as the application locale.
            $table->string('language', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(Booking::tableName().'_event_types', fn (Blueprint $table) => $table->dropColumn('language'));
    }
};

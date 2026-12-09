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
            $table->json('durations')->nullable();
            $table->string('redirect_url', 2048)->nullable();
        });

        Schema::table(Booking::tableName(), function (Blueprint $table) {
            $table->json('type_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(Booking::tableName(), fn (Blueprint $table) => $table->dropColumn('type_snapshot'));
        Schema::table(Booking::tableName().'_event_types', fn (Blueprint $table) => $table->dropColumn(['durations', 'redirect_url']));
    }
};

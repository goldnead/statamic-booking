<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Booking::tableName().'_event_types', fn (Blueprint $table) => $table->string('mail_group', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table(Booking::tableName().'_event_types', fn (Blueprint $table) => $table->dropColumn('mail_group'));
    }
};

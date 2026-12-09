<?php

use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new Schedule)->getTable(), function (Blueprint $table) {
            $table->text('feed_token')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new Schedule)->getTable(), function (Blueprint $table) {
            $table->dropColumn('feed_token');
        });
    }
};

<?php

use Goldnead\StatamicBooking\Models\Feed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new Feed)->getTable(), function (Blueprint $table) {
            $table->dateTime('attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new Feed)->getTable(), function (Blueprint $table) {
            $table->dropColumn('attempted_at');
        });
    }
};

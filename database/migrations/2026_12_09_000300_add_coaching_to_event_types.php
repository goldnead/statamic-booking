<?php

use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new EventType)->getTable(), function (Blueprint $table) {
            $table->unsignedBigInteger('coaching_session_type_id')->nullable();
            $table->string('coaching_mode', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new EventType)->getTable(), function (Blueprint $table) {
            $table->dropColumn(['coaching_session_type_id', 'coaching_mode']);
        });
    }
};

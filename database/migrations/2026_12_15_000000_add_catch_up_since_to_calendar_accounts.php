<?php

use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A calendar account that has just been connected must not receive the bookings that existed before, on its own:
        // the scheduled catch-up writes only what was booked after this moment until the host confirms the rest.
        foreach ([GoogleConnection::class, MicrosoftConnection::class, CalDavConnection::class] as $model) {
            $table = (new $model)->getTable();
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'catch_up_since')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dateTime('catch_up_since')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach ([GoogleConnection::class, MicrosoftConnection::class, CalDavConnection::class] as $model) {
            $table = (new $model)->getTable();
            if (Schema::hasColumn($table, 'catch_up_since')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dropColumn('catch_up_since');
                });
            }
        }
    }
};

<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Welle 2, Ticket W2-1: a host is a row of its own.
 *
 * Additive and without downtime: the new table and the new columns are nullable, the data step makes the
 * existing single host the default host and points everything that exists at it. Bookings keep `session_id`
 * and the like for later tickets; nothing here changes behaviour.
 */
return new class extends Migration
{
    /** Tables (suffix after the bookings table name) that get a nullable `host_id`. */
    private const HOST_TABLES = ['_overrides', '_blocks', '_feeds', '_google', '_microsoft', '_caldav', '_event_types', ''];

    public function up(): void
    {
        $prefix = Booking::tableName();

        Schema::create($prefix.'_hosts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            // The id of a Statamic user (rights per host and statamic-teams later). Nothing reads it in wave 2.
            $table->string('user_id', 64)->nullable()->index();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table($prefix.'_schedule', function (Blueprint $table) {
            $table->unsignedBigInteger('host_id')->nullable()->unique();
        });

        foreach (self::HOST_TABLES as $suffix) {
            if (! Schema::hasTable($prefix.$suffix)) {
                continue;
            }

            Schema::table($prefix.$suffix, function (Blueprint $table) {
                $table->unsignedBigInteger('host_id')->nullable()->index();
            });
        }

        // One exception per day and host, no longer one per day for the whole site.
        Schema::table($prefix.'_overrides', function (Blueprint $table) {
            $table->dropUnique(['date']);
            $table->unique(['host_id', 'date']);
        });

        $this->migrateData($prefix);
    }

    /** The existing single host becomes the default host; every row that exists belongs to it. */
    private function migrateData(string $prefix): void
    {
        $email = trim((string) config('statamic-booking.native.host_email'));
        $now = now();

        $hostId = DB::table($prefix.'_hosts')->insertGetId([
            'name' => (string) (config('app.name') ?: 'Host'),
            'email' => $email === '' ? null : $email,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Schedule id 1 is the host's schedule (the one row there ever was); any other row would be stray.
        $schedule = DB::table($prefix.'_schedule')->orderBy('id')->first();
        if ($schedule !== null) {
            DB::table($prefix.'_schedule')->where('id', $schedule->id)->update(['host_id' => $hostId]);
        }

        foreach (['_overrides', '_blocks', '_feeds', '_google', '_microsoft', '_caldav', '_event_types'] as $suffix) {
            if (Schema::hasTable($prefix.$suffix)) {
                DB::table($prefix.$suffix)->whereNull('host_id')->update(['host_id' => $hostId]);
            }
        }

        // Only bookings made here belong to the host. A Cal.com row has no event type and no host of its own.
        DB::table($prefix)->whereNotNull('event_type_id')->whereNull('host_id')->update(['host_id' => $hostId]);
    }

    public function down(): void
    {
        $prefix = Booking::tableName();

        if (Schema::hasTable($prefix.'_overrides')) {
            Schema::table($prefix.'_overrides', function (Blueprint $table) {
                $table->dropUnique(['host_id', 'date']);
                $table->unique('date');
            });
        }

        foreach (self::HOST_TABLES as $suffix) {
            if (Schema::hasTable($prefix.$suffix) && Schema::hasColumn($prefix.$suffix, 'host_id')) {
                Schema::table($prefix.$suffix, function (Blueprint $table) {
                    $table->dropIndex(['host_id']);
                    $table->dropColumn('host_id');
                });
            }
        }

        if (Schema::hasTable($prefix.'_schedule')) {
            Schema::table($prefix.'_schedule', function (Blueprint $table) {
                $table->dropUnique(['host_id']);
                $table->dropColumn('host_id');
            });
        }

        Schema::dropIfExists($prefix.'_hosts');
    }
};

<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Scopes\BookingStatus;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class NativeSchemaAndStatusTest extends TestCase
{
    public function test_schedule_current_attempts_an_insert_first(): void
    {
        DB::enableQueryLog();

        try {
            $schedule = Schedule::current();
            // The first query on the schedule table is the insert (the default host is looked up before it).
            $first = collect(DB::getQueryLog())->first(fn (array $query) => str_contains($query['query'], '_schedule'));
            $this->assertStringStartsWith('insert', $first['query']);
            $this->assertTrue($schedule->is(Schedule::current()));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_payment_hold_statuses_are_translated_filter_options(): void
    {
        foreach (['en' => ['Held', 'Expired'], 'de' => ['Reserviert', 'Verfallen']] as $locale => [$held, $expired]) {
            app()->setLocale($locale);
            $options = (new BookingStatus)->fieldItems()['status']['options'];
            $this->assertSame($held, $options['held'] ?? null);
            $this->assertSame($expired, $options['expired'] ?? null);
        }
    }

    public function test_native_time_columns_are_mysql_datetimes(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_09_000000_create_native_booking_tables.php';
        $original = Schema::getFacadeRoot();
        $connection = new MySqlConnection(DB::connection()->getPdo(), 'testing');
        Schema::swap($connection->getSchemaBuilder());

        try {
            $sql = implode("\n", array_column($connection->pretend(fn () => $migration->up()), 'query'));
        } finally {
            Schema::swap($original);
        }

        foreach (['starts_at', 'ends_at', 'hold_expires_at', 'reminder_sent_at'] as $column) {
            $this->assertStringContainsString("`$column` datetime", $sql);
        }
    }
}

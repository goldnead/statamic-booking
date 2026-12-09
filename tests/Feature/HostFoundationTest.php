<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

/**
 * W2-1: a host is a row of its own, and the single host that exists today becomes the default host.
 */
class HostFoundationTest extends TestCase
{
    protected bool $changesSchema = true;

    #[Test]
    public function the_migration_turns_the_single_host_of_today_into_the_default_host(): void
    {
        $prefix = Booking::tableName();
        $migration = require __DIR__.'/../../database/migrations/2026_12_14_000000_create_booking_hosts.php';

        // Back to the schema as it is before wave 2, then the data of a site that has run for a while.
        $migration->down();
        $this->restartTransaction();
        config(['statamic-booking.native.host_email' => 'adrian@example.com', 'app.name' => 'Adrian']);

        $now = now()->toDateTimeString();
        DB::table($prefix.'_schedule')->insert(['id' => 1, 'timezone' => 'Europe/Vienna', 'weekly' => json_encode(['mon' => [['09:00', '12:00']]]), 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_event_types')->insert(['id' => 5, 'handle' => 'erst', 'title' => 'Erst', 'duration_minutes' => 30, 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_overrides')->insert(['date' => '2027-01-05', 'ranges' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_blocks')->insert(['starts_at' => '2027-01-06 08:00:00', 'ends_at' => '2027-01-06 09:00:00', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_feeds')->insert(['label' => 'Privat', 'url' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_google')->insert(['email' => 'a@example.com', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_microsoft')->insert(['email' => 'a@example.com', 'graph_user_id' => 'g-1', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix.'_caldav')->insert(['server_url' => 'https://dav.example.com', 'username' => 'a', 'created_at' => $now, 'updated_at' => $now]);
        DB::table($prefix)->insert([
            ['endpoint' => 'native:erst', 'external_id' => 'n-1', 'status' => 'booked', 'event_type_id' => 5, 'scheduled_at' => '2027-01-05 09:00:00', 'created_at' => $now, 'updated_at' => $now],
            ['endpoint' => 'native:erst', 'external_id' => 'n-2', 'status' => 'cancelled', 'event_type_id' => 5, 'scheduled_at' => '2027-01-05 10:00:00', 'created_at' => $now, 'updated_at' => $now],
            ['endpoint' => 'beratung', 'external_id' => 'cal-1', 'status' => 'booked', 'event_type_id' => null, 'scheduled_at' => '2027-01-05 11:00:00', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $migration->up();
        $this->restartTransaction();

        $this->assertSame(1, Host::query()->count());
        $host = Host::query()->firstOrFail();
        $this->assertSame('adrian@example.com', $host->email);
        $this->assertSame('Adrian', $host->name);
        $this->assertTrue($host->active);

        $schedule = Schedule::query()->findOrFail(1);
        $this->assertSame($host->id, $schedule->host_id);
        $this->assertSame('Europe/Vienna', $schedule->timezone);
        $this->assertSame([['09:00', '12:00']], $schedule->weekly['mon']);

        foreach (['_overrides', '_blocks', '_feeds', '_google', '_microsoft', '_caldav', '_event_types'] as $suffix) {
            $this->assertSame(0, DB::table($prefix.$suffix)->whereNull('host_id')->count(), $suffix);
            $this->assertSame(1, DB::table($prefix.$suffix)->where('host_id', $host->id)->count(), $suffix);
        }

        // Native bookings (also the cancelled one) belong to the host, the Cal.com row stays hostless.
        $this->assertSame(2, DB::table($prefix)->where('host_id', $host->id)->count());
        $this->assertNull(DB::table($prefix)->where('external_id', 'cal-1')->value('host_id'));

        // What the old code asked for still works and gives the same schedule.
        $this->assertTrue(Schedule::current()->is($schedule));
        $this->assertSame('Europe/Vienna', Host::siteTimezone());
    }

    #[Test]
    public function the_migration_can_be_rolled_back_and_run_again(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_14_000000_create_booking_hosts.php';

        $prefix = Booking::tableName();

        $migration->down();
        $this->restartTransaction();

        $this->assertFalse(Schema::hasTable($prefix.'_hosts'));
        foreach (['_schedule', '_overrides', '_blocks', '_feeds', '_google', '_microsoft', '_caldav', '_event_types', ''] as $suffix) {
            $this->assertFalse(Schema::hasColumn($prefix.$suffix, 'host_id'), $suffix);
        }

        $migration->up();
        $this->restartTransaction();

        $this->assertSame(1, Host::query()->count());
        foreach (['_schedule', '_overrides', '_blocks', '_feeds', '_google', '_microsoft', '_caldav', '_event_types', ''] as $suffix) {
            $this->assertTrue(Schema::hasColumn($prefix.$suffix, 'host_id'), $suffix);
        }
    }

    #[Test]
    public function an_exception_day_is_unique_per_host_and_a_new_row_always_has_a_host(): void
    {
        $first = Host::default();
        $second = Host::query()->create(['name' => 'Zweite']);

        // No host given: the row belongs to the default host (a NULL would slip through a unique index).
        $override = Override::query()->create(['date' => '2027-02-01', 'ranges' => []]);
        $this->assertSame($first->id, $override->host_id);

        // The same day for another host is fine.
        Override::query()->create(['date' => '2027-02-01', 'ranges' => [], 'host_id' => $second->id]);

        // The same day twice for one host is refused by the database.
        $this->expectException(QueryException::class);
        Override::query()->create(['date' => '2027-02-01', 'ranges' => []]);
    }

    #[Test]
    public function rows_without_a_host_count_for_the_default_host_only(): void
    {
        $first = Host::default();
        $second = Host::query()->create(['name' => 'Zweite']);
        Block::query()->create(['starts_at' => '2027-02-01 08:00:00', 'ends_at' => '2027-02-01 09:00:00']);
        DB::table((new Block)->getTable())->insert(['host_id' => null, 'starts_at' => '2027-02-02 08:00:00', 'ends_at' => '2027-02-02 09:00:00']);
        Block::query()->create(['starts_at' => '2027-02-03 08:00:00', 'ends_at' => '2027-02-03 09:00:00', 'host_id' => $second->id]);

        $this->assertSame(2, Block::query()->forHost($first)->count());
        $this->assertSame(1, Block::query()->forHost($second)->count());
    }

    #[Test]
    public function a_site_without_a_host_row_gets_one_on_first_use(): void
    {
        Host::query()->delete();
        config(['statamic-booking.native.host_email' => 'host@example.com']);

        $host = Host::default();

        $this->assertSame('host@example.com', $host->email);
        $this->assertTrue(Schedule::current()->host->is($host));
        $this->assertTrue(Host::default()->is($host));
    }

    #[Test]
    public function a_second_host_has_its_own_schedule_and_the_default_stays_the_oldest(): void
    {
        $first = Host::default();
        $second = Host::query()->create(['name' => 'Zweite', 'email' => 'zweite@example.com']);

        $this->assertTrue(Host::default()->is($first));
        $this->assertNotSame(Schedule::forHost($first)->id, Schedule::forHost($second)->id);
        $this->assertSame($second->id, Schedule::forHost($second)->host_id);
        $this->assertTrue(Schedule::forHost($second)->is(Schedule::forHost($second)));
    }

    #[Test]
    public function the_watchdog_throws_when_single_host_code_runs_on_a_site_with_several_hosts(): void
    {
        Schedule::current();
        Host::query()->create(['name' => 'Zweite']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Schedule::forHost()');

        Schedule::current();
    }

    #[Test]
    public function the_global_lock_and_the_site_timezone_work_with_several_hosts(): void
    {
        $second = Host::query()->create(['name' => 'Zweite']);
        Schedule::forHost($second)->update(['timezone' => 'Asia/Tokyo']);

        Schedule::ensureLockRow();
        DB::transaction(function (): void {
            $this->assertTrue(Schedule::lockCurrent()->host->is(Host::default()));
        });
        $this->assertSame('Europe/Berlin', Host::siteTimezone());
    }
}

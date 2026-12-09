<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class SlotFinderTest extends TestCase
{
    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();

        Schedule::current()->update(['weekly' => ['mon' => [['10:00', '12:00']]]]);
        $this->type = EventType::query()->create([
            'handle' => 'consultation',
            'title' => 'Consultation',
            'duration_minutes' => 30,
        ]);
    }

    #[Test]
    public function weekly_windows_yield_utc_slots_with_the_configured_interval(): void
    {
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts());

        $this->type->slot_interval_minutes = 15;

        $this->assertSame(['09:00', '09:15', '09:30', '09:45', '10:00', '10:15', '10:30'], $this->starts());

        $day = $this->utc('2026-03-23');
        $slots = (new SlotFinder)->slots($this->type, $day, $day, $this->utc('2026-03-01'));
        $this->assertSame('2026-03-23T09:30:00+00:00', $slots[0]['end']->toIso8601String());
        $this->assertSame('UTC', $slots[0]['start']->timezoneName);
    }

    #[Test]
    public function weekly_windows_keep_local_time_across_the_dst_change(): void
    {
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts('2026-03-23'));
        $this->assertSame(['08:00', '08:30', '09:00', '09:30'], $this->starts('2026-03-30'));
    }

    #[Test]
    public function an_override_closes_or_replaces_a_weekly_window(): void
    {
        $override = Override::query()->create(['date' => '2026-03-23', 'ranges' => []]);
        $this->assertSame([], $this->starts());

        $override->update(['ranges' => [['14:00', '15:00']]]);
        $this->assertSame(['13:00', '13:30'], $this->starts());
    }

    #[Test]
    public function cal_bookings_and_the_requested_type_buffers_use_half_open_intervals(): void
    {
        $this->booking();
        $this->type->buffer_before_minutes = 15;

        // Local 10:00 ends at the booking start. Local 11:00 reaches back into it.
        $this->assertSame(['09:00', '10:30'], $this->starts());

        $this->type->buffer_before_minutes = 0;
        $this->type->buffer_after_minutes = 15;
        $this->assertSame(['10:00', '10:30'], $this->starts());
    }

    #[Test]
    public function an_existing_booking_blocks_with_the_buffers_of_its_own_type(): void
    {
        $other = EventType::query()->create([
            'handle' => 'long', 'title' => 'Long', 'duration_minutes' => 30,
            'buffer_before_minutes' => 15, 'buffer_after_minutes' => 30,
        ]);
        $this->booking(['event_type_id' => $other->id]);

        // Own window is 09:30 to 10:00. The type adds 15 minutes before and 30 after.
        $this->assertSame(['10:30'], $this->starts());

        // Cal.com bookings without a type keep blocking only their own time.
        Booking::query()->update(['event_type_id' => null]);
        $this->assertSame(['09:00', '10:00', '10:30'], $this->starts());
    }

    #[Test]
    public function the_after_buffer_of_an_older_booking_reaches_into_the_window(): void
    {
        $other = EventType::query()->create([
            'handle' => 'retreat', 'title' => 'Retreat', 'duration_minutes' => 30, 'buffer_after_minutes' => 3000,
        ]);
        // Ends two days before the window opens, and the buffer still covers the day.
        $this->booking(['event_type_id' => $other->id, 'scheduled_at' => $this->utc('2026-03-21 20:00')]);

        $this->assertSame([], $this->starts());
        $this->assertSame(['08:00', '08:30', '09:00', '09:30'], $this->starts('2026-03-30'));
    }

    #[Test]
    public function the_before_buffer_of_a_later_booking_reaches_back_into_the_window(): void
    {
        $other = EventType::query()->create([
            'handle' => 'prep', 'title' => 'Prep', 'duration_minutes' => 30, 'buffer_before_minutes' => 45,
        ]);
        $this->booking(['event_type_id' => $other->id, 'scheduled_at' => $this->utc('2026-03-23 11:00')]);

        // The booking starts at 11:00, so its 45 minute lead time begins at 10:15.
        $this->assertSame(['09:00', '09:30'], $this->starts());
    }

    #[Test]
    public function only_holds_with_a_future_expiry_block_and_holds_are_never_upcoming(): void
    {
        $now = $this->utc('2026-03-23 08:00');
        $booking = $this->booking(['status' => Booking::STATUS_HELD, 'hold_expires_at' => $now->subMinute()]);
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts(now: $now));

        $booking->update(['hold_expires_at' => $now]);
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts(now: $now));

        $booking->update(['hold_expires_at' => $now->addMinute()]);
        $this->assertSame(['09:00', '10:00', '10:30'], $this->starts(now: $now));
        $this->travelTo($now);
        $this->assertSame(0, Booking::query()->upcoming()->count());
    }

    #[Test]
    public function cancelled_bookings_do_not_block_but_requests_and_reschedules_do(): void
    {
        $booking = $this->booking(['status' => Booking::STATUS_CANCELLED]);
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts());

        foreach ([Booking::STATUS_REQUESTED, Booking::STATUS_RESCHEDULED] as $status) {
            $booking->update(['status' => $status]);
            $this->assertSame(['09:00', '10:00', '10:30'], $this->starts());
        }
    }

    #[Test]
    public function blocks_and_tagged_busy_sources_are_combined(): void
    {
        Block::query()->create(['starts_at' => $this->utc('2026-03-23 09:00'), 'ends_at' => $this->utc('2026-03-23 09:30')]);
        $fake = new class implements BusySource
        {
            public function busy(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return [[CarbonImmutable::parse('2026-03-23 10:00 UTC'), CarbonImmutable::parse('2026-03-23 10:30 UTC')]];
            }
        };
        $this->app->instance($fake::class, $fake);
        $this->app->tag([$fake::class], 'statamic-booking.busy-sources');

        $this->assertSame(['09:30', '10:30'], $this->starts(finder: $this->app->make(SlotFinder::class)));
    }

    #[Test]
    public function notice_and_booking_horizon_allow_starts_at_the_boundary(): void
    {
        $this->type->min_notice_minutes = 30;
        $this->assertSame(['09:30', '10:00', '10:30'], $this->starts(now: $this->utc('2026-03-23 09:00')));

        $this->type->max_days_ahead = 1;
        $this->assertSame(['09:00', '09:30'], $this->starts(now: $this->utc('2026-03-22 09:30')));
    }

    #[Test]
    public function daily_limit_counts_only_the_requested_type_on_the_local_day(): void
    {
        $this->type->daily_limit = 1;
        $booking = $this->booking(['scheduled_at' => $this->utc('2026-03-22 23:30')]);
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->starts());

        $booking->update(['event_type_id' => $this->type->id]);
        $this->assertSame([], $this->starts());
        $this->assertTrue($this->type->bookings()->first()->is($booking));
    }

    #[Test]
    public function is_free_matches_the_exact_slot_and_inactive_types_have_no_slots(): void
    {
        $finder = new SlotFinder;
        $now = $this->utc('2026-03-01');
        $this->assertTrue($finder->isFree($this->type, CarbonImmutable::parse('2026-03-23 10:00 Europe/Berlin'), $now));
        $this->assertFalse($finder->isFree($this->type, $this->utc('2026-03-23 09:01'), $now));

        $this->type->active = false;
        $this->assertFalse($finder->isFree($this->type, $this->utc('2026-03-23 09:00'), $now));
        $this->assertSame([], $this->starts());
    }

    #[Test]
    public function cal_webhook_blocks_the_utc_slot_with_a_berlin_app_timezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        config([
            'app.timezone' => 'Europe/Berlin',
            'statamic-booking.endpoints' => ['beratung' => ['secret' => 'geheim']],
        ]);
        date_default_timezone_set('Europe/Berlin');

        try {
            Schedule::current()->update(['weekly' => ['mon' => [['08:00', '11:00']]]]);
            $this->deliver($this->created(['payload' => [
                'startTime' => '2026-03-23T09:00:00Z',
                'endTime' => '2026-03-23T09:30:00Z',
            ]]))->assertOk();

            $slots = $this->starts();
            $this->assertNotContains('09:00', $slots);
            $this->assertContains('07:00', $slots);
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    #[Test]
    public function a_booking_without_duration_blocks_for_the_requested_type_duration(): void
    {
        $this->booking(['duration_minutes' => null]);

        $this->assertSame(['09:00', '10:00', '10:30'], $this->starts());
    }

    #[Test]
    public function utc_end_of_day_does_not_add_a_schedule_day(): void
    {
        $window = [['10:00', '11:00']];
        Schedule::current()->update(['weekly' => ['mon' => $window, 'tue' => $window]]);
        $day = $this->utc('2026-03-23');
        $slots = (new SlotFinder)->slots($this->type, $day, $day->endOfDay(), $this->utc('2026-03-01'));

        $this->assertSame(['2026-03-23 09:00', '2026-03-23 09:30'], array_map(
            fn (array $slot) => $slot['start']->format('Y-m-d H:i'),
            $slots,
        ));
    }

    #[Test]
    public function bookings_are_queried_from_one_day_before_the_window(): void
    {
        DB::enableQueryLog();
        try {
            $this->starts();
            // MySQL quotes identifiers with backticks, SQLite with double quotes.
            $queries = collect(DB::getQueryLog())->map(fn (array $query) => ['query' => str_replace('`', '"', $query['query'])] + $query);
            $query = $queries->first(fn (array $query) => str_contains($query['query'], '"scheduled_at" <'));
            $this->assertNotNull($query, 'No query on scheduled_at was logged.');
            $this->assertStringContainsString('"scheduled_at" >=', $query['query']);
            $this->assertContains('2026-03-21 23:00:00', $query['bindings']);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function starts(string $date = '2026-03-23', ?CarbonImmutable $now = null, ?SlotFinder $finder = null): array
    {
        $day = $this->utc($date);

        return array_map(
            fn (array $slot) => $slot['start']->format('H:i'),
            ($finder ?? new SlotFinder)->slots($this->type, $day, $day, $now ?? $this->utc('2026-03-01')),
        );
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::query()->create($attributes + [
            'endpoint' => 'cal',
            'external_id' => 'cal-1',
            'status' => Booking::STATUS_BOOKED,
            'scheduled_at' => $this->utc('2026-03-23 09:30'),
            'duration_minutes' => 30,
        ]);
    }

    private function utc(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'UTC');
    }
}

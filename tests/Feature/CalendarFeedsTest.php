<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedBusySource;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;

class CalendarFeedsTest extends TestCase
{
    private const URL = 'https://calendar.example/private.ics?secret=token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-20T12:00:00Z'));
        Http::preventStrayRequests();
    }

    public function test_a_tzid_event_blocks_the_slot_through_the_tagged_source(): void
    {
        $feed = $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:berlin
        DTSTART;TZID=Europe/Berlin:20260323T103000
        DTEND;TZID=Europe/Berlin:20260323T110000
        END:VEVENT
        ICS);

        $this->assertSame([['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']], $feed->busy);
        $this->assertSame(['09:00', '10:00', '10:30'], $this->slots('2026-03-23'));
        $feed->update(['active' => false]);
        $this->assertSame(['09:00', '09:30', '10:00', '10:30'], $this->slots('2026-03-23'));
        Http::assertSentCount(1);
    }

    public function test_all_day_dates_follow_schedule_midnight_and_exclude_the_end_date(): void
    {
        $feed = $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:all-day
        DTSTART;VALUE=DATE:20260329
        END:VEVENT
        BEGIN:VEVENT
        UID:explicit-end
        DTSTART;VALUE=DATE:20260405
        DTEND;VALUE=DATE:20260407
        END:VEVENT
        ICS);

        $this->assertSame(['2026-03-28T23:00:00+00:00', '2026-03-29T22:00:00+00:00'], $feed->busy[0]);
        $this->assertSame([], $this->slots('2026-03-29'));
        $this->assertSame(['08:00', '08:30', '09:00', '09:30'], $this->slots('2026-03-30'));
        $this->assertSame([], $this->slots('2026-04-06'));
        $this->assertCount(4, $this->slots('2026-04-07'));
    }

    public function test_weekly_floating_events_skip_exclusions_and_move_overrides(): void
    {
        $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:weekly
        DTSTART:20260323T100000
        DURATION:PT30M
        RRULE:FREQ=WEEKLY;COUNT=4
        EXDATE:20260330T100000
        END:VEVENT
        BEGIN:VEVENT
        UID:weekly
        RECURRENCE-ID:20260406T100000
        DTSTART:20260406T110000
        DTEND:20260406T113000
        END:VEVENT
        BEGIN:VEVENT
        UID:weekly
        RECURRENCE-ID:20260413T100000
        STATUS:CANCELLED
        END:VEVENT
        ICS);

        $this->assertSame(['09:30', '10:00', '10:30'], $this->slots('2026-03-23'));
        $this->assertCount(4, $this->slots('2026-03-30'));
        $this->assertSame(['08:00', '08:30', '09:30'], $this->slots('2026-04-06'));
        $this->assertCount(4, $this->slots('2026-04-13'));
    }

    public function test_only_nonempty_opaque_events_block_and_overlaps_are_merged(): void
    {
        $feed = $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:transparent
        DTSTART:20260323T090000Z
        DTEND:20260323T110000Z
        TRANSP:TRANSPARENT
        END:VEVENT
        BEGIN:VEVENT
        UID:cancelled
        DTSTART:20260323T090000Z
        DTEND:20260323T110000Z
        STATUS:CANCELLED
        END:VEVENT
        BEGIN:VEVENT
        UID:zero
        DTSTART:20260323T090000Z
        END:VEVENT
        BEGIN:VEVENT
        UID:later
        DTSTART:20260323T094500Z
        DURATION:PT30M
        END:VEVENT
        BEGIN:VEVENT
        UID:earlier
        DTSTART:20260323T093000Z
        DTEND:20260323T100000Z
        END:VEVENT
        ICS);

        $this->assertSame([['2026-03-23T09:30:00+00:00', '2026-03-23T10:15:00+00:00']], $feed->busy);
        $this->assertSame(['09:00', '10:30'], $this->slots('2026-03-23'));
    }

    public function test_not_modified_only_updates_the_fetch_time(): void
    {
        $feed = $this->feed([
            'busy' => [['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']],
            'etag' => '"calendar-1"',
            'last_modified' => 'Fri, 20 Mar 2026 10:00:00 GMT',
            'fetched_at' => now()->subMinutes(20),
            'last_error' => 'Previous error',
        ]);
        $busy = $feed->busy;
        Http::fake([self::URL => Http::response('', 304)]);

        (new FeedFetcher)->refresh($feed);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('If-None-Match', '"calendar-1"')
            && $request->hasHeader('If-Modified-Since', 'Fri, 20 Mar 2026 10:00:00 GMT'));
        $this->assertSame($busy, $feed->fresh()->busy);
        $this->assertTrue($feed->fresh()->fetched_at->equalTo(now()));
        $this->assertSame('Previous error', $feed->fresh()->last_error);
        $this->assertSame('"calendar-1"', $feed->fresh()->etag);
    }

    public static function failures(): array
    {
        return ['http' => [500, 2], 'invalid calendar' => [200, 1], 'too large' => [201, 1]];
    }

    #[DataProvider('failures')]
    public function test_failures_preserve_the_cache_and_keep_the_address_out_of_diagnostics(int $status, int $attempts): void
    {
        $body = $status === 201 ? str_repeat('x', 5 * 1024 * 1024 + 1) : self::URL;
        Http::fake([self::URL => Http::response($body, $status)]);
        Log::spy();
        $busy = [['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']];
        $feed = $this->feed(['busy' => $busy, 'fetched_at' => now()->subDay()]);
        $fetchedAt = $feed->fetched_at;

        (new FeedFetcher)->refresh($feed);
        $feed->refresh();

        Http::assertSentCount($attempts);
        $this->assertSame($busy, $feed->busy);
        $this->assertTrue($feed->fetched_at->equalTo($fetchedAt));
        $this->assertNotEmpty($feed->last_error);
        $this->assertStringNotContainsString(self::URL, $feed->last_error);
        Log::shouldHaveReceived('warning')->once()->with('Booking calendar refresh failed.', [
            'feed_id' => $feed->id,
            'label' => $feed->label,
        ]);
    }

    public function test_webcal_is_rewritten_and_other_protocols_are_rejected(): void
    {
        $feed = $this->feed(['url' => str_replace('https://', 'webcal://', self::URL)]);
        Http::fake([self::URL => Http::response($this->calendar(''))]);
        $fetcher = new FeedFetcher;

        $fetcher->refresh($feed);
        $this->assertSame([], $feed->fresh()->busy);

        foreach (['file:///private/calendar.ics', 'ftp://calendar.example/private.ics'] as $url) {
            $invalid = $this->feed(['url' => $url]);
            $fetcher->refresh($invalid);
            $this->assertSame('Invalid HTTP(S) calendar address.', $invalid->fresh()->last_error);
        }

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::URL);
    }

    public function test_custom_prefix_encryption_command_and_scheduler(): void
    {
        config(['statamic-booking.table' => 'termine']);
        foreach (glob(__DIR__.'/../../database/migrations/*.php') as $migration) {
            (require $migration)->up();
        }
        $feed = $this->feed();
        $this->assertNotSame(self::URL, DB::table('termine_feeds')->value('url'));
        $this->assertSame(self::URL, $feed->fresh()->url);
        $this->assertArrayNotHasKey('url', $feed->toArray());

        Http::fake([self::URL => Http::response($this->calendar(<<<'ICS'
        BEGIN:VEVENT
        UID:custom-prefix
        DTSTART:20260323T093000Z
        DTEND:20260323T100000Z
        END:VEVENT
        ICS), 200, ['ETag' => '"updated"', 'Last-Modified' => 'Fri, 20 Mar 2026 12:00:00 GMT'])]);
        $this->feed(['active' => false]);

        $this->artisan('statamic:booking:feeds')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('"updated"', $feed->fresh()->etag);
        $this->assertSame('Fri, 20 Mar 2026 12:00:00 GMT', $feed->fresh()->last_modified);
        $source = app(FeedBusySource::class);
        $from = CarbonImmutable::parse('2026-03-23T09:00:00Z');
        $this->assertSame([], $source->busy($from, $from->addMinutes(30)));
        $this->assertCount(1, $source->busy($from, $from->addMinutes(31)));

        $event = collect(app(ConsoleSchedule::class)->events())->first(fn ($event) => str_contains($event->command, 'statamic:booking:feeds'));
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_refresh_stale_only_fetches_active_feeds_with_expired_or_missing_cache(): void
    {
        $fresh = $this->feed(['url' => 'https://calendar.example/fresh', 'fetched_at' => now()->subSeconds(60)]);
        $stale = $this->feed(['fetched_at' => now()->subSeconds(61)]);
        $missing = $this->feed();
        $this->feed(['url' => 'https://calendar.example/inactive', 'active' => false]);
        Http::fake([self::URL => Http::response($this->calendar(''))]);

        (new FeedFetcher)->refreshStale();

        Http::assertSentCount(2);
        $this->assertTrue($fresh->fresh()->fetched_at->equalTo(now()->subSeconds(60)));
        $this->assertTrue($stale->fresh()->fetched_at->equalTo(now()));
        $this->assertTrue($missing->fresh()->fetched_at->equalTo(now()));
    }

    private function feed(array $attributes = []): Feed
    {
        return Feed::query()->create($attributes + ['label' => 'Personal calendar', 'url' => self::URL]);
    }

    private function fetchCalendar(string $events): Feed
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->calendar($events))]);
        (new FeedFetcher)->refresh($feed);
        $feed->refresh();
        $this->assertNull($feed->last_error);

        return $feed;
    }

    private function calendar(string $events): string
    {
        return "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Booking tests//EN\n".$events."\nEND:VCALENDAR\n";
    }

    private function slots(string $date): array
    {
        Schedule::current()->update(['weekly' => array_fill_keys(
            ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], [['10:00', '12:00']]
        )]);
        $type = new EventType(['active' => true, 'duration_minutes' => 30, 'max_days_ahead' => 60]);
        $day = CarbonImmutable::parse($date, 'Europe/Berlin');

        return array_map(fn ($slot) => $slot['start']->format('H:i'), app(SlotFinder::class)->slots($type, $day, $day));
    }
}

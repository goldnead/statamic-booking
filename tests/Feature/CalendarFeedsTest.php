<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Feeds\FeedBusySource;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Feeds\HostResolver;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\ParseException;
use Sabre\VObject\Settings;

class CalendarFeedsTest extends TestCase
{
    private const URL = 'https://calendar.example/private.ics?secret=token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-20T12:00:00Z'));
        Http::preventStrayRequests();
        $this->app->bind(HostResolver::class, fn () => new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'other.example' => ['2606:4700:4700::1111'],
                    'internal.example' => ['93.184.215.14', '::1'],
                    default => ['93.184.215.14'],
                };
            }
        });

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

    public function test_not_modified_keeps_the_cache_and_clears_the_error(): void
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

        app(FeedFetcher::class)->refresh($feed);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('If-None-Match', '"calendar-1"')
            && $request->hasHeader('If-Modified-Since', 'Fri, 20 Mar 2026 10:00:00 GMT'));
        $this->assertSame($busy, $feed->fresh()->busy);
        $this->assertTrue($feed->fresh()->fetched_at->equalTo(now()));
        $this->assertNull($feed->fresh()->last_error);
        $this->assertSame('"calendar-1"', $feed->fresh()->etag);
    }

    public static function failures(): array
    {
        return [
            'http' => [500, 2, \RuntimeException::class],
            'invalid calendar' => [200, 1, ParseException::class],
            'too large' => [201, 1, \LengthException::class],
        ];
    }

    #[DataProvider('failures')]
    public function test_failures_preserve_the_cache_and_keep_the_address_out_of_diagnostics(int $status, int $attempts, string $exception): void
    {
        $body = $status === 201 ? str_repeat('x', 5 * 1024 * 1024 + 1) : self::URL;
        Http::fake([self::URL => Http::response($body, $status)]);
        Log::spy();
        $busy = [['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']];
        $feed = $this->feed(['busy' => $busy, 'fetched_at' => now()->subDay()]);
        $fetchedAt = $feed->fetched_at;

        app(FeedFetcher::class)->refresh($feed);
        $feed->refresh();

        Http::assertSentCount($attempts);
        $this->assertSame($busy, $feed->busy);
        $this->assertTrue($feed->fetched_at->equalTo($fetchedAt));
        $this->assertNotEmpty($feed->last_error);
        $this->assertStringNotContainsString(self::URL, $feed->last_error);
        Log::shouldHaveReceived('warning')->once()->with('Booking calendar refresh failed.', [
            'feed_id' => $feed->id,
            'label' => $feed->label,
            'error' => $feed->last_error,
            'exception' => $exception,
        ]);
    }

    public function test_webcal_is_rewritten_and_other_protocols_are_rejected(): void
    {
        $feed = $this->feed(['url' => str_replace('https://', 'webcal://', self::URL)]);
        Http::fake([self::URL => Http::response($this->calendar(''))]);
        $fetcher = app(FeedFetcher::class);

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
        $this->assertSame(15, $event->expiresAt);
    }

    public function test_refresh_stale_only_fetches_active_feeds_with_expired_or_missing_cache(): void
    {
        $fresh = $this->feed(['url' => 'https://calendar.example/fresh', 'fetched_at' => now()->subSeconds(60)]);
        $stale = $this->feed(['fetched_at' => now()->subSeconds(61)]);
        $missing = $this->feed();
        $this->feed(['url' => 'https://calendar.example/inactive', 'active' => false]);
        Http::fake([self::URL => Http::response($this->calendar(''))]);

        app(FeedFetcher::class)->refreshStale();

        Http::assertSentCount(2);
        $this->assertTrue($fresh->fresh()->fetched_at->equalTo(now()->subSeconds(60)));
        $this->assertTrue($stale->fresh()->fetched_at->equalTo(now()));
        $this->assertTrue($missing->fresh()->fetched_at->equalTo(now()));
    }

    public function test_old_daily_series_still_blocks_slots_and_restores_sabres_limit(): void
    {
        $limit = Settings::$maxRecurrences;
        $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:daily
        DTSTART:20100101T093000Z
        DTEND:20100101T100000Z
        RRULE:FREQ=DAILY
        END:VEVENT
        ICS);

        $this->assertSame(['09:00', '10:00', '10:30'], $this->slots('2026-03-23'));
        $this->assertSame($limit, Settings::$maxRecurrences);
    }

    public function test_bad_events_do_not_hide_valid_events(): void
    {
        Log::spy();
        $feed = $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:missing-start
        END:VEVENT
        BEGIN:VEVENT
        UID:bad-end
        DTSTART:20260323T090000Z
        DTEND:bad
        END:VEVENT
        BEGIN:VEVENT
        UID:bad-syntax
        DTSTART:20260323T090000Z
        DTEND:20260323T093000Z
        THIS IS NOT A PROPERTY
        END:VEVENT
        BEGIN:VEVENT
        UID:good
        DTSTART:20260323T093000Z
        DTEND:20260323T100000Z
        END:VEVENT
        ICS);

        $this->assertSame([['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']], $feed->busy);
        Log::shouldHaveReceived('debug')->times(3)->with('Skipping invalid booking calendar event.');
    }

    public function test_unknown_timezone_uses_the_schedule_timezone(): void
    {
        $feed = $this->fetchCalendar(<<<'ICS'
        BEGIN:VEVENT
        UID:unknown-zone
        DTSTART;TZID=Unknown/Calendar:20260323T103000
        DTEND;TZID=Unknown/Calendar:20260323T110000
        END:VEVENT
        ICS);

        $this->assertSame([['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']], $feed->busy);
    }

    public function test_http_is_upgraded_and_three_relative_redirects_are_followed(): void
    {
        $feed = $this->feed(['url' => str_replace('https://', 'http://', self::URL)]);
        Http::fake([
            self::URL => Http::response('', 301, ['Location' => '/one']),
            'https://calendar.example/one' => Http::response('', 303, ['Location' => 'two']),
            'https://calendar.example/two' => Http::response('', 308, ['Location' => '/three']),
            'https://calendar.example/three' => Http::response($this->calendar('')),
        ]);

        app(FeedFetcher::class)->refresh($feed);

        Http::assertSentCount(4);
        $this->assertSame([], $feed->fresh()->busy);
    }

    public function test_each_hop_pins_the_validated_ip_at_its_https_port(): void
    {
        $target = 'https://other.example:8443/feed';
        Http::fake([
            self::URL => Http::response('', 302, ['Location' => $target]),
            $target => Http::response($this->calendar('')),
        ]);
        $pins = [];
        Http::globalMiddleware(function ($handler) use (&$pins) {
            return function ($request, $options) use ($handler, &$pins) {
                $pins[] = $options['curl'][CURLOPT_RESOLVE];

                return $handler($request, $options);
            };
        });

        app(FeedFetcher::class)->refresh($this->feed());

        $this->assertSame([
            ['calendar.example:443:93.184.215.14'],
            ['other.example:8443:[2606:4700:4700::1111]'],
        ], $pins);
        Http::assertSentCount(2);
    }

    public function test_a_fourth_redirect_is_not_followed(): void
    {
        Http::fake([self::URL => Http::response('', 307, ['Location' => self::URL])]);
        $feed = $this->feed();

        app(FeedFetcher::class)->refresh($feed);

        Http::assertSentCount(4);
        $this->assertNotNull($feed->fresh()->last_error);
    }

    public function test_a_redirect_cannot_downgrade_to_http(): void
    {
        Http::fake([self::URL => Http::response('', 302, ['Location' => 'http://calendar.example/plain'])]);
        $feed = $this->feed();

        app(FeedFetcher::class)->refresh($feed);

        Http::assertSentCount(1);
        $this->assertNotNull($feed->fresh()->last_error);
    }

    public function test_every_resolved_address_is_checked_on_redirects(): void
    {
        Http::fake([self::URL => Http::response('', 302, ['Location' => 'https://internal.example/feed'])]);
        $feed = $this->feed();

        app(FeedFetcher::class)->refresh($feed);

        Http::assertSentCount(1);
        $this->assertSame('Calendar host is not allowed.', $feed->fresh()->last_error);
    }

    public function test_private_ip_literals_are_blocked_unless_enabled(): void
    {
        $url = 'https://127.0.0.1/feed';
        Http::fake([$url => Http::response($this->calendar(''))]);
        $feed = $this->feed(['url' => $url]);

        app(FeedFetcher::class)->refresh($feed);

        Http::assertNothingSent();
        $this->assertSame('Calendar host is not allowed.', $feed->fresh()->last_error);
        config(['statamic-booking.native.feeds.allow_private_hosts' => true]);
        app(FeedFetcher::class)->refresh($feed);
        Http::assertSentCount(1);
        $this->assertNull($feed->fresh()->last_error);
    }

    public function test_failed_refresh_is_throttled_for_two_minutes(): void
    {
        $feed = $this->feed(['fetched_at' => now()->subDay()]);
        Http::fake([self::URL => Http::response('', 500)]);
        $fetcher = app(FeedFetcher::class);

        $fetcher->refreshStale();
        $this->assertTrue($feed->fresh()->attempted_at->equalTo(now()));
        $this->travel(119)->seconds();
        $fetcher->refreshStale();
        Http::assertSentCount(2);
        $this->travel(1)->second();
        $fetcher->refreshStale();
        Http::assertSentCount(4);
    }

    #[DataProvider('bookingActions')]
    public function test_a_stale_feed_is_refreshed_before_reserving_a_slot(bool $reschedule): void
    {
        $this->slots('2026-03-23');
        $type = EventType::query()->create(['title' => 'Call', 'handle' => 'call', 'duration_minutes' => 30]);
        $service = app(BookingService::class);
        $guest = ['name' => 'Guest', 'email' => 'guest@example.com'];
        $start = CarbonImmutable::parse('2026-03-23T09:30:00Z');
        $old = $reschedule ? $service->book($type, $start->subMinutes(30), $guest)['booking'] : null;
        $this->feed(['fetched_at' => now()->subMinutes(2)]);
        Http::fake([self::URL => Http::response($this->calendar(<<<'ICS'
        BEGIN:VEVENT
        UID:new-conflict
        DTSTART:20260323T093000Z
        DTEND:20260323T100000Z
        END:VEVENT
        ICS))]);

        try {
            $old === null ? $service->book($type, $start, $guest) : $service->reschedule($old, $start);
            $this->fail('The refreshed calendar should block the slot.');
        } catch (SlotTakenException) {
            Http::assertSentCount(1);
            $this->assertNull($old?->fresh()->cancelled_at);
        }
    }

    public static function bookingActions(): array
    {
        return ['book' => [false], 'reschedule' => [true]];
    }

    private function feed(array $attributes = []): Feed
    {
        return Feed::query()->create($attributes + ['label' => 'Personal calendar', 'url' => self::URL]);
    }

    private function fetchCalendar(string $events): Feed
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->calendar($events))]);
        app(FeedFetcher::class)->refresh($feed);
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

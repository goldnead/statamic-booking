<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Exception;
use Goldnead\StatamicBooking\Actions\RefreshCalendarFeed;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedBusySource;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Feeds\HostResolver;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class FeedHardeningTest extends TestCase
{
    private const URL = 'https://calendar.example/private.ics?secret=token';

    private array $resolved = ['93.184.215.14'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-20T12:00:00Z'));
        Http::preventStrayRequests();
        $test = $this;
        $this->app->bind(HostResolver::class, fn () => new class($test) extends HostResolver
        {
            public function __construct(private readonly FeedHardeningTest $test) {}

            public function resolve(string $host): array
            {
                return $this->test->resolved();
            }
        });
    }

    public function resolved(): array
    {
        return $this->resolved;
    }

    // 1. Unhealthy feeds must not count as free calendars.

    public function test_a_never_fetched_feed_blocks_every_slot_and_the_booking_check(): void
    {
        $feed = $this->feed();
        Log::spy();

        $this->assertSame([], $this->slots('2026-03-23'));
        $type = new EventType(['active' => true, 'duration_minutes' => 30, 'max_days_ahead' => 60]);
        $this->assertFalse(app(SlotFinder::class)->isFree($type, CarbonImmutable::parse('2026-03-23T09:00:00Z')));
        Log::shouldHaveReceived('error')->twice()->with('Booking calendar feed is unhealthy.', \Mockery::on(
            fn (array $context) => $context['feed_id'] === $feed->id && $context['reason'] === 'never_fetched',
        ));
    }

    public function test_a_feed_older_than_the_maximum_age_blocks_and_a_fresh_one_does_not(): void
    {
        $feed = $this->feed(['busy' => [], 'fetched_at' => now()->subMinutes(359)]);
        $this->assertCount(4, $this->slots('2026-03-23'));

        $feed->update(['fetched_at' => now()->subMinutes(361)]);
        Log::spy();
        $this->assertSame([], $this->slots('2026-03-23'));
        Log::shouldHaveReceived('error')->once()->with('Booking calendar feed is unhealthy.', \Mockery::on(
            fn (array $context) => $context['feed_id'] === $feed->id && $context['reason'] === 'stale',
        ));

        config(['statamic-booking.native.feeds.max_age_minutes' => 600]);
        $this->assertCount(4, $this->slots('2026-03-23'));
    }

    public function test_the_ignore_policy_keeps_the_old_behaviour_and_inactive_feeds_never_block(): void
    {
        $feed = $this->feed();
        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->assertCount(4, $this->slots('2026-03-23'));

        $feed->update(['busy' => [['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']], 'fetched_at' => now()->subDay()]);
        $this->assertSame(['09:00', '10:00', '10:30'], $this->slots('2026-03-23'));

        config(['statamic-booking.native.feeds.when_unhealthy' => 'block']);
        $this->assertSame([], $this->slots('2026-03-23'));
        $feed->update(['active' => false]);
        $this->assertCount(4, $this->slots('2026-03-23'));
    }

    public function test_the_busy_source_reports_the_asked_range_as_busy_while_unhealthy(): void
    {
        $this->feed();
        $from = CarbonImmutable::parse('2026-03-23T00:00:00Z');
        $to = $from->addDay();

        $busy = app(FeedBusySource::class)->busy($from, $to);

        $this->assertCount(1, $busy);
        $this->assertTrue($busy[0][0]->equalTo($from));
        $this->assertTrue($busy[0][1]->equalTo($to));
    }

    public function test_the_calendar_listing_marks_an_unhealthy_feed_since_when(): void
    {
        $this->signIn();
        $never = $this->feed(['label' => 'Never']);
        $stale = $this->feed(['label' => 'Stale', 'fetched_at' => now()->subMinutes(400), 'busy' => []]);
        $this->feed(['label' => 'Fresh', 'fetched_at' => now()->subMinutes(5), 'busy' => []]);
        $this->feed(['label' => 'Off', 'active' => false]);

        $rows = collect($this->getJson('/cp/booking/calendars')->assertOk()->json('data'))->keyBy('label');

        $this->assertSame($never->created_at->toIso8601String(), $rows['Never']['unhealthy_since']);
        $this->assertSame(now()->subMinutes(40)->toIso8601String(), $rows['Stale']['unhealthy_since']);
        $this->assertNull($rows['Fresh']['unhealthy_since']);
        $this->assertNull($rows['Off']['unhealthy_since']);
    }

    // 2. Dropped events are counted.

    public function test_dropped_events_are_counted_in_the_log_without_content(): void
    {
        Log::spy();
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->calendar($this->bad('one').$this->good()))]);

        $this->assertTrue(app(FeedFetcher::class)->refresh($feed));

        $this->assertNull($feed->fresh()->last_error);
        Log::shouldHaveReceived('warning')->once()->with('Booking calendar events were dropped.', [
            'feed_id' => $feed->id,
            'events_read' => 2,
            'events_dropped' => 1,
        ]);
    }

    public function test_a_calendar_whose_events_are_all_dropped_is_an_error_and_keeps_the_cache(): void
    {
        Log::spy();
        $busy = [['2026-03-23T09:30:00+00:00', '2026-03-23T10:00:00+00:00']];
        $feed = $this->feed(['busy' => $busy, 'fetched_at' => now()->subHour()]);
        Http::fake([self::URL => Http::response($this->calendar($this->bad('one').$this->bad('two')))]);

        $this->assertFalse(app(FeedFetcher::class)->refresh($feed));

        $feed->refresh();
        $this->assertSame('All calendar events were invalid.', $feed->last_error);
        $this->assertSame($busy, $feed->busy);
        $this->assertTrue($feed->fetched_at->equalTo(now()->subHour()));
        Log::shouldHaveReceived('warning')->with('Booking calendar events were dropped.', [
            'feed_id' => $feed->id,
            'events_read' => 2,
            'events_dropped' => 2,
        ])->once();
        Log::shouldHaveReceived('warning')->with('Booking calendar refresh failed.', \Mockery::on(
            fn (array $context) => $context['error'] === 'All calendar events were invalid.',
        ))->once();
    }

    public function test_an_empty_calendar_is_not_an_error(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->calendar(''))]);

        $this->assertTrue(app(FeedFetcher::class)->refresh($feed));
        $this->assertNull($feed->fresh()->last_error);
    }

    // 3. Exit codes.

    public function test_the_command_counts_feeds_and_fails_when_one_fails(): void
    {
        $this->feed(['url' => 'https://calendar.example/good']);
        $this->feed(['url' => 'https://calendar.example/bad']);
        $this->feed(['url' => 'https://calendar.example/off', 'active' => false]);
        Http::fake([
            'https://calendar.example/good' => Http::response($this->calendar('')),
            'https://calendar.example/bad' => Http::response('', 404),
        ]);

        $this->artisan('statamic:booking:feeds')
            ->expectsOutputToContain('2 feeds, 1 ok, 1 failed')
            ->assertFailed();
    }

    public function test_the_command_succeeds_when_all_feeds_are_fine(): void
    {
        $this->feed();
        Http::fake([self::URL => Http::response($this->calendar(''))]);

        $this->artisan('statamic:booking:feeds')->expectsOutputToContain('1 feeds, 1 ok, 0 failed')->assertSuccessful();
    }

    public function test_the_command_keeps_going_after_an_unexpected_exception(): void
    {
        $this->feed(['url' => 'https://calendar.example/one']);
        $this->feed(['url' => 'https://calendar.example/two']);
        Http::fake(['https://calendar.example/two' => Http::response($this->calendar(''))]);
        $this->app->bind(FeedFetcher::class, fn () => new class(app(HostResolver::class)) extends FeedFetcher
        {
            public function refresh(Feed $feed): bool
            {
                if (str_ends_with((string) $feed->url, '/one')) {
                    throw new Exception('boom');
                }

                return parent::refresh($feed);
            }
        });
        Exceptions::fake();

        $this->artisan('statamic:booking:feeds')->expectsOutputToContain('2 feeds, 1 ok, 1 failed')->assertFailed();
        Exceptions::assertReportedCount(1);
    }

    // 4. Deadline.

    public function test_an_exhausted_budget_logs_the_skipped_feeds(): void
    {
        Log::spy();
        $this->feed(['url' => 'https://calendar.example/one']);
        $this->feed(['url' => 'https://calendar.example/two']);

        app(FeedFetcher::class)->refreshStale(60, 0.0);

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->with('Booking calendar refresh deadline exceeded.', [
            'feeds_skipped' => 2,
            'feeds_total' => 2,
        ]);
    }

    public function test_a_feed_aborted_by_the_deadline_records_the_reason(): void
    {
        $feed = $this->feed();

        $method = new ReflectionMethod(FeedFetcher::class, 'refreshFeed');
        $result = $method->invoke(app(FeedFetcher::class), $feed, hrtime(true) + 100_000);

        $this->assertFalse($result);
        Http::assertNothingSent();
        $this->assertSame('Refresh deadline exceeded.', $feed->fresh()->last_error);
    }

    // 5. Log cause and DNS.

    public function test_the_failure_log_names_the_cause_but_never_the_address(): void
    {
        Log::spy();
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('', 404)]);

        app(FeedFetcher::class)->refresh($feed);

        Log::shouldHaveReceived('warning')->once()->with('Booking calendar refresh failed.', [
            'feed_id' => $feed->id,
            'label' => $feed->label,
            'error' => 'Calendar request returned HTTP 404.',
            'exception' => RuntimeException::class,
        ]);
    }

    public function test_a_dns_failure_has_its_own_message(): void
    {
        $this->resolved = [];
        $feed = $this->feed();

        app(FeedFetcher::class)->refresh($feed);

        Http::assertNothingSent();
        $this->assertSame('Calendar host could not be resolved.', $feed->fresh()->last_error);
    }

    // 8. NAT64.

    public static function nat64(): array
    {
        return [
            'well-known prefix' => ['64:ff9b::5db8:d70e'],
            'well-known prefix with a private IPv4' => ['64:ff9b::a00:1'],
            'local-use prefix' => ['64:ff9b:1::5db8:d70e'],
        ];
    }

    #[DataProvider('nat64')]
    public function test_nat64_addresses_are_not_allowed(string $address): void
    {
        $this->resolved = [$address];
        $feed = $this->feed();

        app(FeedFetcher::class)->refresh($feed);

        Http::assertNothingSent();
        $this->assertSame('Calendar host is not allowed.', $feed->fresh()->last_error);
    }

    public function test_nat64_literals_are_blocked_unless_private_hosts_are_enabled(): void
    {
        $url = 'https://[64:ff9b::a00:1]/feed';
        Http::fake([$url => Http::response($this->calendar(''))]);
        $feed = $this->feed(['url' => $url]);

        app(FeedFetcher::class)->refresh($feed);
        Http::assertNothingSent();
        $this->assertSame('Calendar host is not allowed.', $feed->fresh()->last_error);

        config(['statamic-booking.native.feeds.allow_private_hosts' => true]);
        app(FeedFetcher::class)->refresh($feed);
        Http::assertSentCount(1);
    }

    // 9. Errors that are no longer swallowed.

    public function test_the_refresh_action_reports_unexpected_errors_without_the_address(): void
    {
        Exceptions::fake();
        $feed = $this->feed();
        $this->app->instance(FeedFetcher::class, new class(app(HostResolver::class)) extends FeedFetcher
        {
            public function refresh(Feed $feed): bool
            {
                throw new Exception('SQL failed for '.$feed->url);
            }
        });

        try {
            (new RefreshCalendarFeed)->run(new Collection([$feed]), []);
            $this->fail('The action should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(__('statamic-booking::cp.refresh_failed'), $exception->getMessage());
        }

        Exceptions::assertReported(fn (RuntimeException $reported) => ! str_contains($reported->getMessage(), 'secret=token')
            && str_contains($reported->getMessage(), (string) $feed->id));
    }

    public function test_a_feed_edited_during_the_fetch_is_logged(): void
    {
        Log::spy();
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed) {
            Feed::query()->find($feed->id)->update(['url' => 'https://calendar.example/new.ics']);

            return Http::response($this->calendar(''));
        }]);

        app(FeedFetcher::class)->refresh($feed);

        Log::shouldHaveReceived('info')->once()->with('Booking calendar feed changed during refresh.', ['feed_id' => $feed->id]);
        $this->assertNull(Feed::query()->find($feed->id)->fetched_at);
    }

    private function signIn(): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-test-'.uniqid())->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    private function feed(array $attributes = []): Feed
    {
        return Feed::query()->create($attributes + ['label' => 'Personal calendar', 'url' => self::URL]);
    }

    private function bad(string $uid): string
    {
        return "BEGIN:VEVENT\nUID:$uid\nEND:VEVENT\n";
    }

    private function good(): string
    {
        return "BEGIN:VEVENT\nUID:good\nDTSTART:20260323T093000Z\nDTEND:20260323T100000Z\nEND:VEVENT\n";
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

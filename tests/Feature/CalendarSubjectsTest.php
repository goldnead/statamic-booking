<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CalDav\SyncCalDavEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarCatchUp;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Feeds\HostResolver;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Google\GoogleEventSync;
use Goldnead\StatamicBooking\Native\Google\GoogleWriter;
use Goldnead\StatamicBooking\Native\Google\SyncGoogleEvent;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Native\Microsoft\SyncMicrosoftEvent;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * W2-4: the target calendar is the host's, a group session is one event for all its guests, a collective
 * booking is an event in the calendar of each participant. Google carries the whole matrix; Microsoft and CalDAV
 * share the mechanics and have their own cases in the sections below.
 */
class CalendarSubjectsTest extends TestCase
{
    private const GOOGLE = 'https://www.googleapis.com/calendar/v3';

    private Host $anna;

    private Host $ben;

    private EventType $annaType;

    private EventType $benType;

    private EventType $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config([
            'statamic-booking.native.host_email' => 'host@example.com',
            'statamic-booking.native.google.client_id' => 'client-id.apps.googleusercontent.com',
            'statamic-booking.native.google.client_secret' => 'client-secret',
            'app.url' => 'http://localhost',
        ]);
        Mail::fake();

        $this->anna = Host::default();
        $this->ben = Host::query()->create(['name' => 'Ben', 'email' => 'ben@example.com']);
        foreach ([$this->anna, $this->ben] as $host) {
            Schedule::forHost($host)->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '13:00']]]]);
        }

        $this->annaType = EventType::query()->create(['handle' => 'anna', 'title' => 'Beratung', 'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'host_id' => $this->anna->id, 'location_value' => 'https://meeting.example.com']);
        $this->benType = EventType::query()->create(['handle' => 'ben', 'title' => 'Beratung', 'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'host_id' => $this->ben->id, 'location_value' => 'https://meeting.example.com']);
        $this->group = EventType::query()->create([
            'handle' => 'chorprobe', 'title' => 'Chorprobe', 'kind' => EventType::KIND_GROUP, 'capacity' => 3, 'duration_minutes' => 60,
            'slot_interval_minutes' => 60, 'host_id' => $this->anna->id, 'location_value' => 'https://meeting.example.com',
        ]);
        Http::preventStrayRequests();
    }

    /** A connected Google account of a host with one calendar, chosen as its target. */
    private function google(Host $host, string $calendar, bool $target = true): GoogleCalendarEntry
    {
        $account = GoogleConnection::create([
            'email' => $calendar.'@example.com', 'host_id' => $host->id,
            'access_token' => 'ya29.access', 'access_expires_at' => now()->addHour(), 'refresh_token' => '1//refresh',
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST,
            'connected_at' => now(),
        ]);

        return GoogleCalendarEntry::create([
            'google_id' => $account->id, 'calendar_id' => $calendar, 'summary' => $calendar, 'is_primary' => true,
            'writable' => true, 'read_busy' => false, 'is_target' => $target, 'fetched_at' => now(), 'busy' => [],
        ]);
    }

    private function fakeGoogle(): void
    {
        Http::fake([self::GOOGLE.'/calendars/*' => Http::response(['id' => 'x'])]);
    }

    /** @return list<array{method: string, calendar: string, event: string|null, data: array<string, mixed>}> */
    private function calls(?string $method = null): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            if (preg_match('#/calendars/([^/]+)/events(?:/([^/?]+))?#', $request->url(), $match) === 1 && ($method === null || $request->method() === $method)) {
                $calls[] = ['method' => $request->method(), 'calendar' => urldecode($match[1]), 'event' => $match[2] ?? null, 'data' => $request->data()];
            }
        }

        return $calls;
    }

    private function book(EventType $type, string $email, string $time = '2026-12-08T10:00:00Z'): Booking
    {
        return DB::transaction(fn () => app(BookingService::class)->book($type->fresh(), CarbonImmutable::parse($time), ['name' => 'Gast '.strtok($email, '@'), 'email' => $email, 'timezone' => 'UTC']))['booking'];
    }

    /** A collective appointment of Anna (organiser) and Ben, the way the collective booking path will leave it. */
    private function collective(Host ...$hosts): Booking
    {
        $type = EventType::query()->create(['handle' => 'beide', 'title' => 'Gemeinsam', 'kind' => EventType::KIND_COLLECTIVE, 'duration_minutes' => 60, 'host_id' => $this->anna->id]);
        $booking = Booking::create([
            'endpoint' => 'native:beide', 'external_id' => 'c0110000-0000-4000-8000-000000000001', 'event_type_id' => $type->id,
            'host_id' => $this->anna->id, 'scheduled_at' => CarbonImmutable::parse('2026-12-08T11:00:00Z'), 'duration_minutes' => 60,
            'name' => 'Maria', 'email' => 'maria@example.com', 'status' => Booking::STATUS_BOOKED,
        ]);
        $booking->hosts()->attach(array_map(fn (Host $host) => $host->id, $hosts));
        ExternalCalendars::booking($booking);

        return $booking;
    }

    // One target per host

    #[Test]
    public function a_booking_goes_only_to_the_calendar_of_its_own_host(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();

        $this->book($this->annaType, 'a@example.com');
        $this->assertSame(['anna-cal'], array_column($this->calls('POST'), 'calendar'));

        $this->book($this->benType, 'b@example.com');
        $this->assertSame(['anna-cal', 'ben-cal'], array_column($this->calls('POST'), 'calendar'));
        $this->assertSame(2, GoogleEvent::query()->count());
    }

    #[Test]
    public function every_host_has_exactly_one_target_and_choosing_another_leaves_the_other_hosts_alone(): void
    {
        $first = $this->google($this->anna, 'anna-cal');
        $ben = $this->google($this->ben, 'ben-cal');
        $second = GoogleCalendarEntry::create([
            'google_id' => $first->google_id, 'calendar_id' => 'anna-work', 'summary' => 'Work', 'writable' => true, 'is_target' => false,
        ]);

        $this->assertSame($first->id, TargetCalendar::current($this->anna)['id']);
        $this->assertSame($ben->id, TargetCalendar::current($this->ben)['id']);

        TargetCalendar::set('google', $second->id);

        $this->assertSame($second->id, TargetCalendar::current($this->anna)['id']);
        $this->assertFalse($first->fresh()->is_target);
        $this->assertTrue($ben->fresh()->is_target, 'the target of the other host stays');

        // Clearing the choice of one host (the default host's without a host) leaves Ben's.
        TargetCalendar::set('google', null);
        $this->assertNull(TargetCalendar::current($this->anna));
        $this->assertSame($ben->id, TargetCalendar::current($this->ben)['id']);
    }

    // Group sessions

    #[Test]
    public function three_guests_of_a_session_are_one_event_that_follows_the_seats(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->fakeGoogle();

        $this->book($this->group, 'a@example.com');
        $this->book($this->group, 'b@example.com');
        $this->book($this->group, 'c@example.com');

        $session = GroupSession::query()->sole();
        $key = CalendarSubject::sessionKey($session->id);
        $this->assertSame([$key], GoogleEvent::query()->pluck('booking_external_id')->all());

        $calls = $this->calls();
        $this->assertSame(['POST', 'PATCH', 'PATCH'], array_column($calls, 'method'), 'one insert, then updates');
        $this->assertSame('Chorprobe (1/3)', $calls[0]['data']['summary']);
        $this->assertSame('Chorprobe (2/3)', $calls[1]['data']['summary']);
        $this->assertSame('Chorprobe (3/3)', $calls[2]['data']['summary']);
        $this->assertSame('2026-12-08T10:00:00Z', $calls[0]['data']['start']['dateTime']);
        $this->assertSame('2026-12-08T11:00:00Z', $calls[0]['data']['end']['dateTime']);
        $this->assertSame($key, $calls[0]['data']['extendedProperties']['private']['statamic_booking']);
        $this->assertSame(GoogleClient::eventId($key), $calls[0]['data']['id']);
        $this->assertSame('https://meeting.example.com', $calls[2]['data']['location']);
        $this->assertArrayNotHasKey('conferenceData', $calls[0]['data']);

        // Names, no addresses: the calendar may be shared.
        $this->assertStringContainsString('Gast a', $calls[2]['data']['description']);
        $this->assertStringContainsString('Gast c', $calls[2]['data']['description']);
        $this->assertStringNotContainsString('@', $calls[2]['data']['description']);
    }

    #[Test]
    public function a_cancelling_guest_updates_the_event_and_the_last_one_removes_it(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->fakeGoogle();
        $a = $this->book($this->group, 'a@example.com');
        $b = $this->book($this->group, 'b@example.com');

        app(BookingService::class)->cancel($a, CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        $last = array_values($this->calls())[count($this->calls()) - 1];
        $this->assertSame('PATCH', $last['method']);
        $this->assertSame('Chorprobe (1/3)', $last['data']['summary']);
        $this->assertStringNotContainsString('Gast a', $last['data']['description']);
        $this->assertSame(1, GoogleEvent::query()->count());

        app(BookingService::class)->cancel($b, CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        $deletes = $this->calls('DELETE');
        $this->assertCount(1, $deletes);
        $this->assertSame(GoogleClient::eventId(CalendarSubject::sessionKey(GroupSession::query()->sole()->id)), $deletes[0]['event']);
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    #[Test]
    public function cancelling_the_session_removes_its_one_event(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->fakeGoogle();
        $this->book($this->group, 'a@example.com');
        $this->book($this->group, 'b@example.com');

        app(BookingService::class)->cancelSession(GroupSession::query()->sole());

        $this->assertCount(1, $this->calls('DELETE'));
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    #[Test]
    public function a_session_of_another_host_goes_to_that_hosts_calendar(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();
        $benGroup = EventType::query()->create([
            'handle' => 'ben-gruppe', 'title' => 'Ben Gruppe', 'kind' => EventType::KIND_GROUP, 'capacity' => 4, 'duration_minutes' => 60,
            'slot_interval_minutes' => 60, 'host_id' => $this->ben->id,
        ]);

        $this->book($benGroup, 'a@example.com');

        $this->assertSame(['ben-cal'], array_column($this->calls(), 'calendar'));
        $this->assertSame('Ben Gruppe (1/4)', $this->calls()[0]['data']['summary']);
    }

    #[Test]
    public function an_event_still_goes_when_its_host_has_no_target_any_more(): void
    {
        $this->google($this->anna, 'anna-cal');
        $ben = $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();
        $benGroup = EventType::query()->create([
            'handle' => 'ben-gruppe', 'title' => 'Ben Gruppe', 'kind' => EventType::KIND_GROUP, 'capacity' => 4, 'duration_minutes' => 60,
            'slot_interval_minutes' => 60, 'host_id' => $this->ben->id,
        ]);
        $this->book($benGroup, 'a@example.com');
        $this->assertSame(1, GoogleEvent::query()->count());

        // Ben leaves the target calendar, then the session is cancelled: the event must not stay behind.
        $ben->forceFill(['is_target' => false])->save();
        app(BookingService::class)->cancelSession(GroupSession::query()->sole());

        $this->assertSame(0, GoogleEvent::query()->count());
        $this->assertCount(1, $this->calls('DELETE'));
    }

    // Collective bookings

    #[Test]
    public function a_collective_booking_is_an_event_in_every_participants_calendar_and_goes_from_all_when_cancelled(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();

        $booking = $this->collective($this->anna, $this->ben);

        $posts = $this->calls('POST');
        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($posts, 'calendar'));
        $this->assertSame('Gemeinsam with Maria', $posts[0]['data']['summary']);
        $this->assertSame('Gemeinsam with Maria', $posts[1]['data']['summary']);
        $this->assertEqualsCanonicalizing(
            [$booking->external_id, $booking->external_id.'#'.$this->ben->id],
            GoogleEvent::query()->pluck('booking_external_id')->all(),
        );
        $this->assertCount(2, array_unique(array_column(array_column($posts, 'data'), 'id')), 'two events with their own ids');

        $booking->forceFill(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        ExternalCalendars::booking($booking);

        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($this->calls('DELETE'), 'calendar'));
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    #[Test]
    public function a_participant_without_a_target_calendar_is_skipped_without_an_error(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->fakeGoogle();
        $carl = Host::query()->create(['name' => 'Carl']);

        $this->collective($this->anna, $this->ben, $carl);

        $this->assertSame(['anna-cal'], array_column($this->calls(), 'calendar'));
        $this->assertSame(1, GoogleEvent::query()->count());
    }

    #[Test]
    public function the_scheduled_catch_up_writes_the_events_of_every_host_and_stays_quiet_afterwards(): void
    {
        $this->book($this->group, 'a@example.com');
        $this->book($this->annaType, 'x@example.com', '2026-12-08T12:00:00Z');
        $this->book($this->benType, 'y@example.com');
        $this->collective($this->anna, $this->ben);

        $this->google($this->anna, 'anna-cal');
        $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();

        $this->artisan('statamic:booking:google')->assertSuccessful();
        // Anna: group session, her single booking and the collective booking. Ben: his single booking and his part of the collective one.
        $this->assertSame(5, GoogleEvent::query()->count());
        $this->assertCount(5, $this->calls('POST'));

        $before = count($this->calls());
        $this->artisan('statamic:booking:google')->assertSuccessful();
        $this->assertSame($before, count($this->calls()), 'nothing left to write');
    }

    // Microsoft: the same mechanics, its own calls

    private int $graphEvents = 0;

    /** @var array<string, string> Calendar of every Outlook event the fake made. */
    private array $graphCalendars = [];

    private function outlook(Host $host, string $calendar): MicrosoftCalendarEntry
    {
        $account = MicrosoftConnection::create([
            'graph_user_id' => 'identity-'.$calendar, 'email' => $calendar.'@outlook.com', 'host_id' => $host->id, 'scope' => MicrosoftClient::SCOPES,
            'access_token' => 'access-token', 'refresh_token' => 'refresh-token', 'access_expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);

        return MicrosoftCalendarEntry::create([
            'microsoft_id' => $account->id, 'calendar_id' => $calendar, 'summary' => $calendar, 'is_primary' => true,
            'writable' => true, 'read_busy' => false, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ])->load('account');
    }

    private function fakeGraph(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() === 'POST' && preg_match('#/me/calendars/([^/]+)/events#', $request->url(), $match) === 1) {
                $id = 'graph-'.++$this->graphEvents;
                $this->graphCalendars[$id] = urldecode($match[1]);

                return Http::response(['id' => $id], 201);
            }

            return Http::response(['id' => 'x'], $request->method() === 'DELETE' ? 204 : 200);
        });
    }

    /** @return list<array{method: string, calendar: string, data: array<string, mixed>}> */
    private function graphCalls(?string $method = null): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            if (str_starts_with($request->url(), 'https://graph.microsoft.com/v1.0/me/') && ($method === null || $request->method() === $method)) {
                preg_match('#/me/(?:calendars/([^/]+)/events|events/([^/?]+))#', $request->url(), $match);
                $calls[] = ['method' => $request->method(), 'calendar' => urldecode($match[1] ?? '') ?: ($this->graphCalendars[urldecode($match[2] ?? '')] ?? '?'), 'data' => $request->data()];
            }
        }

        return $calls;
    }

    #[Test]
    public function outlook_writes_each_hosts_bookings_to_its_own_calendar(): void
    {
        $this->outlook($this->anna, 'anna-cal');
        $this->outlook($this->ben, 'ben-cal');
        $this->fakeGraph();

        $this->book($this->annaType, 'a@example.com');
        $this->book($this->benType, 'b@example.com');

        $this->assertSame(['anna-cal', 'ben-cal'], array_column($this->graphCalls('POST'), 'calendar'));
    }

    #[Test]
    public function a_host_moving_to_outlook_leaves_the_google_target_of_the_other_host_alone(): void
    {
        $annaGoogle = $this->google($this->anna, 'anna-cal');
        $benGoogle = $this->google($this->ben, 'ben-cal');
        $benOutlook = $this->outlook($this->ben, 'ben-outlook');
        $benOutlook->update(['is_target' => false]);

        TargetCalendar::set('microsoft', $benOutlook->id);

        $this->assertSame('microsoft', TargetCalendar::current($this->ben)['provider']);
        $this->assertFalse($benGoogle->fresh()->is_target);
        $this->assertSame('google', TargetCalendar::current($this->anna)['provider']);
        $this->assertTrue($annaGoogle->fresh()->is_target);
    }

    #[Test]
    public function outlook_gets_one_event_for_a_session_and_loses_it_with_the_last_guest(): void
    {
        $this->outlook($this->anna, 'anna-cal');
        $this->fakeGraph();

        $a = $this->book($this->group, 'a@example.com');
        $b = $this->book($this->group, 'b@example.com');
        $c = $this->book($this->group, 'c@example.com');

        $this->assertSame(['POST', 'PATCH', 'PATCH'], array_column($this->graphCalls(), 'method'));
        $calls = $this->graphCalls();
        $this->assertSame('Chorprobe (1/3)', $calls[0]['data']['subject']);
        $this->assertSame('Chorprobe (3/3)', $calls[2]['data']['subject']);
        $this->assertStringNotContainsString('@', $calls[2]['data']['body']['content']);
        $this->assertSame(1, MicrosoftEvent::query()->count());

        foreach ([$a, $b, $c] as $guest) {
            app(BookingService::class)->cancel($guest, CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        }

        $this->assertCount(1, $this->graphCalls('DELETE'));
        $this->assertSame(0, MicrosoftEvent::query()->count());
    }

    #[Test]
    public function outlook_gets_a_collective_event_per_participant_and_loses_them_all_on_cancellation(): void
    {
        $this->outlook($this->anna, 'anna-cal');
        $this->outlook($this->ben, 'ben-cal');
        $this->fakeGraph();

        $booking = $this->collective($this->anna, $this->ben);

        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($this->graphCalls('POST'), 'calendar'));
        $this->assertEqualsCanonicalizing([$booking->external_id, $booking->external_id.'#'.$this->ben->id], MicrosoftEvent::query()->pluck('booking_external_id')->all());

        $booking->forceFill(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        ExternalCalendars::booking($booking);

        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($this->graphCalls('DELETE'), 'calendar'));
        $this->assertSame(0, MicrosoftEvent::query()->count());
    }

    // CalDAV

    private const CALDAV_HOME = 'https://p12-caldav.icloud.com/123456/calendars/';

    /** @var array<string, string> Calendar object resources the fake server holds, by path. */
    private array $store = [];

    private function dav(Host $host, string $calendar): CalDavCalendarEntry
    {
        $account = CalDavConnection::create([
            'label' => $calendar, 'server_url' => 'https://caldav.icloud.com/', 'username' => $calendar.'@icloud.com', 'password' => 'app-password',
            'home_url' => self::CALDAV_HOME, 'connected_at' => now(), 'host_id' => $host->id,
        ]);

        return CalDavCalendarEntry::create([
            'caldav_id' => $account->id, 'url' => self::CALDAV_HOME.$calendar.'/', 'summary' => $calendar, 'writable' => true,
            'read_busy' => false, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ])->load('account');
    }

    private function fakeDav(): void
    {
        $this->app->bind(HostResolver::class, fn () => new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        Http::fake(function (Request $request) {
            $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));
            $exists = isset($this->store[$path]);

            return match ($request->method()) {
                'PUT' => $request->hasHeader('If-None-Match') && $exists
                    ? Http::response('', 412)
                    : tap(Http::response('', $exists ? 204 : 201, ['ETag' => '"e'.crc32($request->body()).'"']), fn () => $this->store[$path] = $request->body()),
                'DELETE' => $this->refuseDelete ? Http::response('', 500) : ($exists ? tap(Http::response('', 204), function () use ($path): void {
                    unset($this->store[$path]);
                }) : Http::response('', 404)),
                default => Http::response('', 404),
            };
        });
    }

    /** @return list<array{method: string, calendar: string, body: string}> */
    private function davCalls(?string $method = null): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            if (preg_match('#/calendars/([^/]+)/booking-#', rawurldecode($request->url()), $match) === 1 && ($method === null || $request->method() === $method)) {
                $calls[] = ['method' => $request->method(), 'calendar' => $match[1], 'body' => $request->body()];
            }
        }

        return $calls;
    }

    #[Test]
    public function caldav_writes_each_hosts_bookings_to_its_own_calendar(): void
    {
        $this->dav($this->anna, 'anna-cal');
        $this->dav($this->ben, 'ben-cal');
        $this->fakeDav();

        $this->book($this->annaType, 'a@example.com');
        $this->book($this->benType, 'b@example.com');

        $this->assertSame(['anna-cal', 'ben-cal'], array_column($this->davCalls('PUT'), 'calendar'));
        $this->assertSame(2, CalDavEvent::query()->count());
    }

    #[Test]
    public function caldav_keeps_one_resource_for_a_session_and_deletes_it_when_the_session_is_cancelled(): void
    {
        $this->dav($this->anna, 'anna-cal');
        $this->fakeDav();

        $this->book($this->group, 'a@example.com');
        $this->book($this->group, 'b@example.com');
        $this->book($this->group, 'c@example.com');

        $calls = $this->davCalls('PUT');
        $this->assertCount(3, $calls, 'one create, two changes');
        $this->assertCount(1, $this->store, 'one resource for all guests');
        $this->assertStringContainsString('SUMMARY:Chorprobe (3/3)', end($calls)['body']);
        $this->assertStringContainsString('Gast a', end($calls)['body']);
        $this->assertStringNotContainsString('@example.com', end($calls)['body']);
        $this->assertStringContainsString('UID:booking-session-'.GroupSession::query()->sole()->id.'@localhost', $calls[0]['body']);

        app(BookingService::class)->cancelSession(GroupSession::query()->sole());

        $this->assertCount(1, $this->davCalls('DELETE'));
        $this->assertSame([], $this->store);
        $this->assertSame(0, CalDavEvent::query()->count());
    }

    #[Test]
    public function caldav_gets_a_collective_event_per_participant_and_loses_them_all_on_cancellation(): void
    {
        $this->dav($this->anna, 'anna-cal');
        $this->dav($this->ben, 'ben-cal');
        $this->fakeDav();

        $booking = $this->collective($this->anna, $this->ben);

        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($this->davCalls('PUT'), 'calendar'));
        $this->assertEqualsCanonicalizing([$booking->external_id, $booking->external_id.'#'.$this->ben->id], CalDavEvent::query()->pluck('booking_external_id')->all());

        $booking->forceFill(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        ExternalCalendars::booking($booking);

        $this->assertEqualsCanonicalizing(['anna-cal', 'ben-cal'], array_column($this->davCalls('DELETE'), 'calendar'));
        $this->assertSame([], $this->store);
    }

    #[Test]
    public function pruning_forgets_the_events_of_a_session_and_of_every_participant(): void
    {
        $this->google($this->anna, 'anna-cal');
        $this->google($this->ben, 'ben-cal');
        $this->fakeGoogle();
        $this->book($this->group, 'a@example.com');
        $this->collective($this->anna, $this->ben);
        $this->assertSame(3, GoogleEvent::query()->count());

        config(['statamic-booking.keep_days' => 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-20T08:00:00Z'));
        $this->artisan('statamic:booking:prune')->assertSuccessful();

        $this->assertSame(0, Booking::query()->count());
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    #[Test]
    public function the_catch_up_does_not_ask_the_database_again_for_every_booking(): void
    {
        $target = $this->google($this->anna, 'anna-cal');
        $events = app(GoogleEventSync::class);
        $queries = function () use ($target, $events): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            // The way `statamic:booking:google` asks: whether Google shows the event as it should.
            CalendarCatchUp::run('google', $this->anna, collect(), fn (CalendarSubject $subject, ?GoogleEvent $mapping) => $events->isCurrent($subject, $mapping, $target), fn () => null, 50);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add = function (int $number): void {
            $at = CarbonImmutable::parse('2026-12-08T09:00:00Z')->addHours($number);
            $single = Booking::create([
                'endpoint' => 'native:anna', 'external_id' => 'a0000000-0000-4000-8000-0000000000'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'event_type_id' => $this->annaType->id,
                'host_id' => $this->anna->id, 'scheduled_at' => $at, 'duration_minutes' => 60, 'name' => 'Maria', 'email' => 'maria@example.com', 'status' => Booking::STATUS_BOOKED,
            ]);
            $single->hosts()->attach([$this->anna->id, $this->ben->id]);
            $session = GroupSession::create(['event_type_id' => $this->group->id, 'host_id' => $this->anna->id, 'starts_at' => $at, 'capacity' => 3]);
            Booking::create([
                'endpoint' => 'native:chorprobe', 'external_id' => 'b0000000-0000-4000-8000-0000000000'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), 'event_type_id' => $this->group->id,
                'host_id' => $this->anna->id, 'session_id' => $session->id, 'scheduled_at' => $at, 'duration_minutes' => 60, 'name' => 'Gast', 'email' => 'gast'.$number.'@example.com', 'status' => Booking::STATUS_BOOKED,
            ]);
        };

        $add(1);
        $one = $queries();
        foreach ([2, 3, 4, 5] as $number) {
            $add($number);
        }

        $this->assertSame($one, $queries(), 'five bookings of each kind cost the same number of queries as one');
    }

    #[Test]
    public function the_catch_up_marker_of_a_new_account_is_compared_in_the_time_zone_eloquent_wrote_created_at_in(): void
    {
        // The application runs east of UTC: `created_at` is written as local time, the marker is a UTC moment.
        $before = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        config(['app.timezone' => 'Europe/Berlin']);

        try {
            $make = fn (string $id) => Booking::create([
                'endpoint' => 'native:anna', 'external_id' => $id, 'event_type_id' => $this->annaType->id, 'host_id' => $this->anna->id,
                'scheduled_at' => CarbonImmutable::parse('2026-12-09T09:00:00Z'), 'duration_minutes' => 60, 'name' => 'Maria', 'email' => 'maria@example.com', 'status' => Booking::STATUS_BOOKED,
            ]);
            $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
            $make('a0000000-0000-4000-8000-00000000aaaa');
            $this->travel(5)->minutes();
            $connected = CarbonImmutable::now();
            $this->travel(5)->minutes();
            $make('a0000000-0000-4000-8000-00000000bbbb');

            $since = fn () => Booking::query()->tap(CalendarCatchUp::since($connected))->pluck('external_id')->all();

            $this->assertSame(['a0000000-0000-4000-8000-00000000bbbb'], $since(), 'only the booking made after the connection is new');
        } finally {
            date_default_timezone_set($before);
        }
    }

    // Keys whose booking is gone fall back to the default host: what the job reports must not land on that host's account

    /** @var bool Whether the fake provider refuses a DELETE with a server error. */
    private bool $refuseDelete = false;

    /** Two hosts with an account each; Anna (the default host) has an old, unrelated write error. Ben's booking is pruned afterwards. */
    private function bensEventWithAGoneBooking(string $provider): array
    {
        $entry = match ($provider) {
            'google' => fn (Host $host, string $calendar) => $this->google($host, $calendar),
            'microsoft' => fn (Host $host, string $calendar) => $this->outlook($host, $calendar),
            default => fn (Host $host, string $calendar) => $this->dav($host, $calendar),
        };
        $anna = $entry($this->anna, 'anna-cal');
        $ben = $entry($this->ben, 'ben-cal');

        match ($provider) {
            'google' => Http::fake(fn (Request $request) => Http::response(['id' => 'x'], $request->method() === 'DELETE' && $this->refuseDelete ? 500 : 200)),
            'microsoft' => Http::fake(function (Request $request) {
                if ($request->method() === 'POST') {
                    return Http::response(['id' => 'graph-ben'], 201);
                }

                return Http::response(['id' => 'x'], $request->method() === 'DELETE' ? ($this->refuseDelete ? 500 : 204) : 200);
            }),
            default => $this->fakeDav(),
        };

        $booking = $this->book($this->benType, 'gast@example.com');
        $this->assertSame(1, match ($provider) {
            'google' => GoogleEvent::query()->count(),
            'microsoft' => MicrosoftEvent::query()->count(),
            default => CalDavEvent::query()->count(),
        });
        $anna->account->forceFill(['write_error' => 'an old problem of Anna', 'write_failed_at' => now()])->save();
        $key = $booking->external_id;
        $booking->delete();

        return [$anna->account, $ben->account, $key];
    }

    /** @return list<array{string}> */
    public static function providers(): array
    {
        return [['google'], ['microsoft'], ['caldav']];
    }

    private function runJob(string $provider, string $key): void
    {
        match ($provider) {
            'google' => SyncGoogleEvent::dispatchSync($key),
            'microsoft' => SyncMicrosoftEvent::dispatchSync($key),
            default => SyncCalDavEvent::dispatchSync($key),
        };
    }

    #[Test]
    #[DataProvider('providers')]
    public function removing_the_event_of_a_gone_booking_leaves_the_error_of_the_default_hosts_account_alone(string $provider): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking($provider);

        $this->runJob($provider, $key);

        $this->assertSame(0, match ($provider) {
            'google' => GoogleEvent::query()->count(),
            'microsoft' => MicrosoftEvent::query()->count(),
            default => CalDavEvent::query()->count(),
        }, 'the event is taken out of the account that holds it');
        $this->assertSame('an old problem of Anna', $anna->fresh()->write_error, 'a success for Ben\'s old event says nothing about Anna\'s account');
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_cancelled_booking_loses_its_event_even_when_its_host_has_left_the_provider(string $provider): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking($provider);
        // The booking comes back as a cancelled one, and Ben no longer has a target calendar at this provider.
        $booking = Booking::create([
            'endpoint' => 'native:ben', 'external_id' => $key, 'event_type_id' => $this->benType->id, 'host_id' => $this->ben->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-08T10:00:00Z'), 'duration_minutes' => 60, 'name' => 'Gast', 'email' => 'gast@example.com',
            'status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now(),
        ]);
        match ($provider) {
            'google' => GoogleCalendarEntry::query()->where('google_id', $ben->id)->update(['is_target' => false]),
            'microsoft' => MicrosoftCalendarEntry::query()->where('microsoft_id', $ben->id)->update(['is_target' => false]),
            default => CalDavCalendarEntry::query()->where('caldav_id', $ben->id)->update(['is_target' => false]),
        };

        $this->runJob($provider, $key);

        $this->assertSame(0, match ($provider) {
            'google' => GoogleEvent::query()->count(),
            'microsoft' => MicrosoftEvent::query()->count(),
            default => CalDavEvent::query()->count(),
        });
        $this->assertSame($booking->external_id, $key);
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_failed_removal_of_a_gone_booking_is_blamed_on_the_account_that_holds_the_event(string $provider): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking($provider);
        $this->refuseDelete = true;

        $this->runJob($provider, $key);

        $this->assertSame('an old problem of Anna', $anna->fresh()->write_error, 'the default host is not blamed for Ben\'s event');
        $this->assertNotNull($ben->fresh()->write_error, 'the account that could not delete is told');
    }

    #[Test]
    #[DataProvider('providers')]
    public function the_safety_belt_of_a_new_account_holds_back_old_bookings_for_every_provider(string $provider): void
    {
        $old = $this->book($this->annaType, 'old@example.com', '2026-12-08T09:00:00Z');
        $this->travel(5)->minutes();
        $entry = match ($provider) {
            'google' => $this->google($this->anna, 'anna-cal'),
            'microsoft' => $this->outlook($this->anna, 'anna-cal'),
            default => $this->dav($this->anna, 'anna-cal'),
        };
        $entry->account->forceFill(['catch_up_since' => now()])->save();
        match ($provider) {
            'google' => Http::fake(fn () => Http::response(['id' => 'x'])),
            'microsoft' => Http::fake(fn (Request $request) => Http::response(['id' => 'graph-1'], $request->method() === 'POST' ? 201 : 200)),
            default => $this->fakeDav(),
        };
        $count = fn () => match ($provider) {
            'google' => GoogleEvent::query()->count(),
            'microsoft' => MicrosoftEvent::query()->count(),
            default => CalDavEvent::query()->count(),
        };

        $old->update(['status' => Booking::STATUS_BOOKED]);
        ExternalCalendars::booking($old);
        $this->assertSame(0, $count(), 'a change to a booking from before the connection is not written on its own');

        $this->travel(5)->minutes();
        $this->book($this->annaType, 'new@example.com', '2026-12-08T11:00:00Z');
        $this->assertSame(1, $count(), 'a booking made after the connection is');
    }

    #[Test]
    public function only_standing_guests_let_an_old_session_through_the_safety_belt(): void
    {
        $session = GroupSession::create(['event_type_id' => $this->group->id, 'host_id' => $this->anna->id, 'starts_at' => CarbonImmutable::parse('2026-12-08T09:00:00Z'), 'capacity' => 3]);
        $guest = fn (string $id, string $status) => Booking::create([
            'endpoint' => 'native:chorprobe', 'external_id' => $id, 'event_type_id' => $this->group->id, 'host_id' => $this->anna->id, 'session_id' => $session->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-08T09:00:00Z'), 'duration_minutes' => 60, 'name' => 'Gast', 'email' => $id.'@example.com',
            'status' => $status, 'cancelled_at' => $status === Booking::STATUS_CANCELLED ? now() : null,
        ]);
        $guest('b0000000-0000-4000-8000-000000000001', Booking::STATUS_BOOKED);
        $this->travel(5)->minutes();
        $connected = CarbonImmutable::now();
        $this->travel(5)->minutes();
        $subject = fn () => CalendarSubject::resolve(CalendarSubject::sessionKey($session->id));

        $guest('b0000000-0000-4000-8000-000000000002', Booking::STATUS_CANCELLED);
        $this->assertTrue(CalendarCatchUp::holdsBack($subject(), $connected, false), 'a new guest who has already cancelled is no reason to write the old session');

        $guest('b0000000-0000-4000-8000-000000000003', Booking::STATUS_BOOKED);
        $this->assertFalse(CalendarCatchUp::holdsBack($subject(), $connected, false), 'a new guest who stands is');
        $this->assertFalse(CalendarCatchUp::holdsBack($subject(), $connected, true), 'an event that is there keeps following the session');
    }

    #[Test]
    public function the_catch_up_scope_also_holds_back_the_events_of_the_previous_provider(): void
    {
        // Anna's bookings are in her CalDAV calendar; she then connects Google and makes it her target.
        $dav = $this->dav($this->anna, 'anna-dav');
        $this->fakeDav();
        $old = $this->book($this->annaType, 'old@example.com', '2026-12-08T09:00:00Z');
        $this->travel(5)->minutes();
        $connected = CarbonImmutable::now();
        $this->travel(5)->minutes();
        $new = $this->book($this->annaType, 'new@example.com', '2026-12-08T11:00:00Z');
        $this->assertSame(2, CalDavEvent::query()->count());
        $dav->update(['is_target' => false]);
        $this->google($this->anna, 'anna-google');

        // An old event of a booking that is gone: nothing to write, and not something that waits for the host either.
        CalDavEvent::create(['booking_external_id' => 'gone-key', 'caldav_id' => $dav->caldav_id, 'calendar_url' => $dav->url, 'uid' => 'gone', 'href' => $dav->url.'gone.ics', 'etag' => '"1"', 'state_hash' => 'x']);

        $keys = function (?\Closure $scope): array {
            $dispatched = [];
            CalendarCatchUp::run('google', $this->anna, collect(), fn () => false, function (string $key) use (&$dispatched): void {
                $dispatched[] = $key;
            }, 50, $scope);
            sort($dispatched);

            return $dispatched;
        };

        $this->assertSame([$new->external_id], $keys(CalendarCatchUp::since($connected)), 'the booking from before the connection waits, also the one that is still in the old provider');
        $everything = [$old->external_id, $new->external_id, 'gone-key'];
        sort($everything);
        $this->assertSame($everything, $keys(null), 'without a marker everything moves on');

        $google = GoogleCalendarEntry::query()->firstOrFail();
        $google->account->forceFill(['catch_up_since' => $connected])->save();
        $this->assertSame(1, CalendarCatchUp::waiting(app(GoogleWriter::class), [$google->load('account')]), 'only the old booking waits for the host');
    }

    /** Ben's pruned booking comes back as a cancelled one that now belongs to Anna: the host changed, the event is still in Ben's account. */
    private function handedToAnnaAndCancelled(string $key): void
    {
        Booking::create([
            'endpoint' => 'native:ben', 'external_id' => $key, 'event_type_id' => $this->benType->id, 'host_id' => $this->anna->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-08T10:00:00Z'), 'duration_minutes' => 60, 'name' => 'Gast', 'email' => 'gast@example.com',
            'status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now(),
        ]);
    }

    #[Test]
    #[DataProvider('providers')]
    public function after_a_change_of_host_a_failed_removal_is_blamed_on_the_account_that_holds_the_event(string $provider): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking($provider);
        $this->handedToAnnaAndCancelled($key);
        $this->refuseDelete = true;

        $this->runJob($provider, $key);

        $this->assertSame('an old problem of Anna', $anna->fresh()->write_error, 'Anna\'s account only is the target now, it did not fail');
        $this->assertNotNull($ben->fresh()->write_error, 'the account that holds the event and could not give it up is told');
    }

    #[Test]
    public function an_old_google_mapping_without_an_account_is_taken_out_of_and_blamed_on_the_same_account(): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking('google');
        GoogleEvent::query()->update(['google_id' => null]);
        $this->handedToAnnaAndCancelled($key);
        $this->refuseDelete = true;

        $this->runJob('google', $key);

        $this->assertNotSame('an old problem of Anna', $anna->fresh()->write_error, 'the delete went out through the current target, so that account carries the error');
        $this->assertNull($ben->fresh()->write_error);
    }

    #[Test]
    #[DataProvider('providers')]
    public function after_a_change_of_host_a_removal_clears_the_error_of_the_account_that_held_the_event(string $provider): void
    {
        [$anna, $ben, $key] = $this->bensEventWithAGoneBooking($provider);
        $ben->forceFill(['write_error' => 'an old problem of Ben', 'write_failed_at' => now()])->save();
        $this->handedToAnnaAndCancelled($key);

        $this->runJob($provider, $key);

        $this->assertNull($ben->fresh()->write_error, 'the event could be taken out of Ben\'s account: it works');
        $this->assertSame('an old problem of Anna', $anna->fresh()->write_error, 'nothing was written to Anna\'s account');
    }
}

<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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
}

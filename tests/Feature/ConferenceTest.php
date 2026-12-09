<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Closure;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\Conference\ConferenceBudget;
use Goldnead\StatamicBooking\Native\Conference\ConferenceBudgetExceeded;
use Goldnead\StatamicBooking\Native\Conference\ImmediateAttempt;
use Goldnead\StatamicBooking\Native\Conference\SyncZoomMeeting;
use Goldnead\StatamicBooking\Native\Conference\ZoomClient;
use Goldnead\StatamicBooking\Native\Conference\ZoomException;
use Goldnead\StatamicBooking\Native\Conference\ZoomMeetingSync;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Ics;
use Goldnead\StatamicBooking\Native\IcsFeed;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Goldnead\StatamicBooking\Native\Mail\ConferenceFailedMail;
use Goldnead\StatamicBooking\Native\Mail\MeetingLinkMail;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class ConferenceTest extends TestCase
{
    private const ZOOM_JOIN = 'https://zoom.example.com/j/123456789012?pwd=abc';

    private const GOOGLE = 'https://www.googleapis.com/calendar/v3';

    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    private EventType $type;

    /** @var list<array{string, string}> Zoom calls as [method, path]. */
    private array $zoomCalls = [];

    /** @var Closure(string, string): mixed|null Answers the Zoom meeting calls: (method, path) => response|null for the default. */
    private ?Closure $zoomAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config([
            'statamic-booking.native.host_email' => 'host@example.com',
            'statamic-booking.native.zoom.account_id' => 'acc-1',
            'statamic-booking.native.zoom.client_id' => 'zoom-client',
            'statamic-booking.native.zoom.client_secret' => 'zoom-secret',
            'statamic-booking.native.google.client_id' => 'client-id',
            'statamic-booking.native.google.client_secret' => 'client-secret',
            'statamic-booking.native.microsoft.client_id' => 'ms-id',
            'statamic-booking.native.microsoft.client_secret' => 'ms-secret',
            'app.url' => 'http://localhost',
        ]);
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']], 'tue' => [['09:00', '17:00']], 'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = $this->type('zoom');
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->route($request));
        Mail::fake();
    }

    private function type(?string $provider, array $extra = []): EventType
    {
        return EventType::create($extra + [
            'handle' => 'beratung'.uniqid(), 'title' => 'Erstgespräch', 'duration_minutes' => 30,
            'min_notice_minutes' => 60, 'slot_interval_minutes' => 15, 'conference_provider' => $provider,
            'location_value' => 'https://fixed.example.com/room',
        ]);
    }

    private function book(?EventType $type = null, string $time = '2026-12-08T10:00:00Z'): Booking
    {
        return app(BookingService::class)->book($type ?? $this->type, CarbonImmutable::parse($time), [
            'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin',
        ])['booking'];
    }

    /** @var list<array{string, mixed}> Google / Graph routes: [url needle, response body or Closure]. */
    private array $googleRoutes = [];

    private array $graphRoutes = [];

    /**
     * One stub for the whole test (Laravel runs every registered stub, so stubs added later would not replace it):
     * Zoom answers like the real thing unless `$zoomAnswer` says otherwise, Google and Graph by their route lists.
     */
    private function route(Request $request): mixed
    {
        $url = $request->url();
        if (str_contains($url, 'zoom.us')) {
            if (str_contains($url, '/oauth/token')) {
                return Http::response(['access_token' => 'zoom-access-token', 'expires_in' => 3599]);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            $this->zoomCalls[] = [$request->method(), $path];
            $custom = $this->zoomAnswer?->__invoke($request->method(), $path);
            if ($custom !== null) {
                return $custom;
            }

            return match ($request->method()) {
                'POST' => Http::response(['id' => 123456789012, 'join_url' => self::ZOOM_JOIN], 201),
                'PATCH', 'DELETE' => Http::response('', 204),
                default => Http::response([], 200),
            };
        }

        $routes = str_starts_with($url, self::GOOGLE) ? $this->googleRoutes : (str_starts_with($url, self::GRAPH) ? $this->graphRoutes : []);
        foreach ($routes as [$needle, $answer]) {
            if (str_contains($url, $needle)) {
                return $answer instanceof Closure ? $answer($request) : Http::response($answer);
            }
        }

        return null;
    }

    private function fakeZoom(?Closure $answer = null): void
    {
        $this->zoomCalls = [];
        $this->zoomAnswer = $answer;
    }

    /** @param array<string, mixed>|Closure $answer */
    private function fakeGoogle(array|Closure $answer): void
    {
        $this->googleRoutes = [[self::GOOGLE, $answer]];
    }

    /** @param list<array{string, mixed}> $routes */
    private function fakeGraph(array $routes): void
    {
        $this->graphRoutes = $routes;
    }

    private function zoomCount(string $method): int
    {
        return count(array_filter($this->zoomCalls, fn (array $call) => $call[0] === $method));
    }

    private function google(): GoogleConnection
    {
        $account = GoogleConnection::create([
            'email' => 'host@example.com', 'access_token' => 'ya29.access', 'access_expires_at' => now()->addHour(),
            'refresh_token' => '1//refresh', 'connected_at' => now(),
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST,
        ]);
        GoogleCalendarEntry::create([
            'google_id' => $account->id, 'calendar_id' => 'primary', 'summary' => 'Host', 'is_primary' => true,
            'writable' => true, 'read_busy' => true, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ]);

        return $account;
    }

    private function microsoft(): MicrosoftConnection
    {
        $account = MicrosoftConnection::create([
            'graph_user_id' => 'identity-1', 'email' => 'host@work.example', 'scope' => MicrosoftClient::SCOPES,
            'access_token' => 'access-token-1', 'refresh_token' => 'refresh-token-1',
            'access_expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);
        MicrosoftCalendarEntry::create([
            'microsoft_id' => $account->id, 'calendar_id' => 'primary', 'summary' => 'Calendar', 'is_primary' => true,
            'writable' => true, 'read_busy' => true, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ]);

        return $account;
    }

    private function state(Booking $booking): array
    {
        return Conference::state($booking->fresh());
    }

    // Zoom: making the meeting

    public function test_a_zoom_booking_gets_its_meeting_and_the_first_mail_carries_the_link(): void
    {
        $this->fakeZoom();

        $booking = $this->book();

        $booking->refresh();
        $this->assertSame(Booking::STATUS_BOOKED, $booking->status);
        $this->assertSame(self::ZOOM_JOIN, $booking->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
        $this->assertSame('123456789012', $this->state($booking)['id']);
        $this->assertSame('zoom', $this->state($booking)['provider']);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === self::ZOOM_JOIN);
        Mail::assertNotQueued(MeetingLinkMail::class);
        $this->assertSame(1, $this->zoomCount('POST'));

        Http::assertSent(function (Request $request) use ($booking) {
            if (! str_ends_with($request->url(), '/users/me/meetings')) {
                return false;
            }
            $body = $request->data();

            return $body['type'] === 2
                && $body['start_time'] === '2026-12-08T10:00:00Z'
                && $body['duration'] === 30
                && $body['settings']['waiting_room'] === true
                && $body['settings']['join_before_host'] === false
                && str_contains($body['agenda'], $booking->external_id)
                && ! str_contains((string) json_encode($body), 'maria@example.com');
        });
    }

    public function test_the_zoom_token_comes_from_account_credentials_and_is_cached_encrypted(): void
    {
        $this->fakeZoom();

        $this->book();
        $this->book(time: '2026-12-08T11:00:00Z');

        $tokenCalls = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/oauth/token'));
        $this->assertCount(1, $tokenCalls);
        /** @var Request $token */
        $token = $tokenCalls->first()[0];
        $this->assertSame('Basic '.base64_encode('zoom-client:zoom-secret'), $token->header('Authorization')[0]);
        $this->assertSame('account_credentials', $token->data()['grant_type']);
        $this->assertSame('acc-1', $token->data()['account_id']);
        $cached = cache()->get('statamic-booking:zoom-token:'.sha1('acc-1|zoom-client'));
        $this->assertNotSame('zoom-access-token', $cached);
        $this->assertSame('zoom-access-token', decrypt($cached, false));
    }

    public function test_a_rejected_token_is_asked_for_again_once(): void
    {
        $this->fakeZoom(function (string $method, string $path) {
            static $first = true;
            if ($method === 'POST' && $first) {
                $first = false;

                return Http::response(['message' => 'Invalid access token.'], 401);
            }

            return null;
        });

        $booking = $this->book();

        $this->assertSame(self::ZOOM_JOIN, $booking->fresh()->meeting_url);
        $this->assertSame(2, $this->zoomCount('POST'));
    }

    public function test_a_retry_after_a_half_finished_attempt_never_makes_a_second_meeting(): void
    {
        $this->fakeZoom();
        $booking = $this->book();

        // The same job again, and the catch-up command: the id is on the booking, so nothing is created.
        app(ZoomMeetingSync::class)->sync($booking->external_id);
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('POST'));
        $this->assertSame(0, $this->zoomCount('PATCH'));
    }

    // Zoom: outages never tip over a booking

    /** @return array<string, array{Closure(): mixed}> */
    public static function outages(): array
    {
        return [
            '500' => [fn () => Http::response(['message' => 'down'], 500)],
            '429' => [fn () => Http::response(['message' => 'slow down'], 429)],
            'network' => [function () {
                throw new ConnectionException('timeout');
            }],
        ];
    }

    #[DataProvider('outages')]
    public function test_a_zoom_outage_leaves_the_booking_standing_without_a_link_and_the_catch_up_brings_it(Closure $outage): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? $outage() : null);
        $before = Booking::count();

        $booking = $this->book();

        $this->assertSame($before + 1, Booking::count());
        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->meeting_url);
        $this->assertSame('pending', $this->state($booking)['status']);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === null);
        Mail::assertNotQueued(MeetingLinkMail::class);

        // Zoom is back: the catch-up makes the meeting and the guest gets one short mail with the link.
        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');

        $booking->refresh();
        $this->assertSame(self::ZOOM_JOIN, $booking->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
        Mail::assertQueued(MeetingLinkMail::class, 1);
        Mail::assertQueued(MeetingLinkMail::class, fn ($mail) => $mail->hasTo('maria@example.com') && $mail->meetingUrl === self::ZOOM_JOIN);
    }

    public function test_the_follow_up_mail_updates_the_same_calendar_entry(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $booking = $this->book();
        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');

        Mail::assertQueued(MeetingLinkMail::class, function (MeetingLinkMail $mail) use ($booking) {
            $ics = (fn () => $this->calendarData)->call($mail);

            return str_contains($ics, "SEQUENCE:1\r\n")
                && str_contains($ics, 'UID:'.$booking->external_id.'@localhost')
                && str_contains($ics, 'URL:'.self::ZOOM_JOIN)
                && str_contains($ics, 'LOCATION:'.str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], self::ZOOM_JOIN));
        });
    }

    public function test_the_immediate_attempt_is_not_repeated_for_a_booking_that_already_has_its_meeting(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        Mail::fake();

        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('POST'));
        Mail::assertNothingQueued();
        $this->assertSame(self::ZOOM_JOIN, $booking->fresh()->meeting_url);
    }

    public function test_a_refused_meeting_is_marked_failed_once_and_the_host_is_told_once(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response(['code' => 124, 'message' => 'Invalid access token.'], 400) : null);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame('failed', $this->state($booking)['status']);
        // A refusal is one fixed code (the catch-up tries it again later); Zoom's own words stay in `detail`.
        $this->assertSame('zoom_rejected', $this->state($booking)['error']);
        $this->assertStringContainsString('HTTP 400', $this->state($booking)['detail']);
        Mail::assertQueued(ConferenceFailedMail::class, 1);
        Mail::assertQueued(ConferenceFailedMail::class, fn ($mail) => $mail->hasTo('host@example.com'));

        Artisan::call('statamic:booking:conferences');
        Artisan::call('statamic:booking:conferences');
        Mail::assertQueued(ConferenceFailedMail::class, 1);
        $this->assertSame(1, $this->zoomCount('POST'));
    }

    public function test_missing_zoom_credentials_fail_the_booking_visibly_and_mend_themselves_once_set(): void
    {
        config(['statamic-booking.native.zoom.client_secret' => '']);
        $this->fakeZoom();

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame('failed', $this->state($booking)['status']);
        $this->assertSame('zoom_not_configured', $this->state($booking)['error']);
        $this->assertSame(0, $this->zoomCount('POST'));
        Mail::assertQueued(ConferenceFailedMail::class, 1);

        config(['statamic-booking.native.zoom.client_secret' => 'zoom-secret']);
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(self::ZOOM_JOIN, $booking->fresh()->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
    }

    public function test_no_credential_reaches_the_booking_the_log_or_an_error_text(): void
    {
        Log::spy();
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response(['message' => 'boom'], 500) : null);

        $booking = $this->book();

        $stored = (string) json_encode(DB::table(Booking::tableName())->get()->all());
        foreach (['zoom-secret', 'zoom-access-token', 'zoom-client'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertStringNotContainsString('zoom-secret', (string) json_encode($this->state($booking)));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ! str_contains((string) json_encode($context), 'zoom-secret') && ! str_contains((string) json_encode($context), 'zoom-access-token'));
    }

    // Zoom: moving and deleting

    public function test_a_reschedule_moves_the_same_meeting_and_keeps_the_link(): void
    {
        $this->fakeZoom();
        $old = $this->book();

        $new = app(BookingService::class)->reschedule($old, CarbonImmutable::parse('2026-12-08T13:00:00Z'))['booking'];

        $new->refresh();
        $this->assertSame(self::ZOOM_JOIN, $new->meeting_url);
        $this->assertSame('123456789012', $this->state($new)['id']);
        $this->assertSame(1, $this->zoomCount('POST'), 'no second meeting');
        $this->assertSame(0, $this->zoomCount('DELETE'), 'the old row must not delete the meeting it handed over');
        $this->assertSame(1, $this->zoomCount('PATCH'));
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/meetings/123456789012')
            && $request->data()['start_time'] === '2026-12-08T13:00:00Z');
        $this->assertArrayNotHasKey('conference', $old->fresh()->meta ?? []);
        $this->assertNull($old->fresh()->meeting_url, 'the cancelled old row no longer shows the link that now belongs to the new one');
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === self::ZOOM_JOIN && $mail->hasTo('maria@example.com'));
    }

    public function test_cancelling_deletes_the_meeting(): void
    {
        $this->fakeZoom();
        $booking = $this->book();

        app(BookingService::class)->cancelByHost($booking);

        $this->assertSame(1, $this->zoomCount('DELETE'));
        $booking->refresh();
        $this->assertSame('deleted', $this->state($booking)['status']);
        $this->assertArrayNotHasKey('id', $this->state($booking));
        $this->assertNull($booking->meeting_url);
    }

    public function test_a_meeting_that_is_gone_or_a_refused_delete_never_blocks_the_cancellation(): void
    {
        foreach ([404, 403] as $status) {
            $this->fakeZoom(fn (string $method) => $method === 'DELETE' ? Http::response(['code' => 3001, 'message' => 'Meeting does not exist'], $status) : null);
            Log::spy();
            $booking = $this->book(time: $status === 404 ? '2026-12-08T10:00:00Z' : '2026-12-08T12:00:00Z');

            app(BookingService::class)->cancelByHost($booking);

            $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
            $this->assertSame('deleted', $this->state($booking)['status']);
            $this->assertArrayNotHasKey('id', $this->state($booking));
        }
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_failed_delete_is_retried_by_the_catch_up_when_zoom_was_down(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        $this->fakeZoom(fn (string $method) => $method === 'DELETE' ? Http::response([], 503) : null);
        app(BookingService::class)->cancelByHost($booking);
        $this->assertSame('123456789012', $this->state($booking)['id'], 'still owns the meeting');

        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('DELETE'));
        $this->assertSame('deleted', $this->state($booking)['status']);
    }

    // Zoom: when a meeting exists at all

    public function test_a_request_gets_its_meeting_only_after_confirmation_and_a_rejection_never(): void
    {
        $this->fakeZoom();
        $type = $this->type('zoom', ['requires_confirmation' => true]);
        $booking = $this->book($type);

        $this->assertSame(Booking::STATUS_REQUESTED, $booking->fresh()->status);
        $this->assertSame(0, $this->zoomCount('POST'));
        $this->assertNull($booking->fresh()->meeting_url);

        app(BookingService::class)->confirm($booking);

        $this->assertSame(1, $this->zoomCount('POST'));
        $this->assertSame(self::ZOOM_JOIN, $booking->fresh()->meeting_url);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === self::ZOOM_JOIN);

        $second = $this->book($type, '2026-12-08T12:00:00Z');
        app(BookingService::class)->reject($second);
        $this->assertSame(1, $this->zoomCount('POST'));
        $this->assertNull($second->fresh()->meeting_url);
    }

    public function test_a_held_booking_never_gets_a_meeting(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        $booking->update(['status' => Booking::STATUS_HELD, 'meeting_url' => null, 'meta' => ['answers' => []]]);

        $this->assertNull(Conference::wants($booking->fresh()));
        app(ZoomMeetingSync::class)->sync($booking->external_id);
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('POST'), 'only the first booking made one');
    }

    public function test_the_snapshot_keeps_the_provider_of_the_day_of_booking(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        $this->type->update(['conference_provider' => 'none']);

        $this->assertSame('zoom', Conference::provider($booking->fresh()));
        app(ZoomMeetingSync::class)->sync($booking->external_id);
        $this->assertSame(1, $this->zoomCount('POST'));

        // And the other way round: an appointment made before providers existed is not turned into a meeting.
        $this->type->update(['conference_provider' => 'zoom']);
        $legacy = $this->book(time: '2026-12-08T12:00:00Z');
        $snapshot = $legacy->type_snapshot;
        unset($snapshot['conference_provider']);
        $legacy->update(['type_snapshot' => $snapshot, 'meeting_url' => null, 'meta' => []]);
        $this->assertNull(Conference::provider($legacy->fresh()));
    }

    public function test_none_and_link_event_types_make_no_meeting_and_the_fixed_link_stays(): void
    {
        $this->fakeZoom();

        $link = $this->book($this->type('link', ['location_type' => 'link']));
        $none = $this->book($this->type('none', ['location_type' => 'link']), '2026-12-08T12:00:00Z');
        $old = $this->book($this->type(null, ['location_type' => 'link']), '2026-12-08T14:00:00Z');

        $this->assertSame('https://fixed.example.com/room', $link->fresh()->meeting_url);
        $this->assertSame('https://fixed.example.com/room', $none->fresh()->meeting_url);
        $this->assertSame('https://fixed.example.com/room', $old->fresh()->meeting_url);
        $this->assertSame([], $this->zoomCalls);
    }

    // Where the link shows

    public function test_the_link_shows_on_the_manage_page_in_the_ics_the_feed_and_the_reminder(): void
    {
        $this->fakeZoom();
        $result = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), [
            'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin',
        ]);

        $this->get(route('statamic-booking.native.manage', ['token' => $result['token']]))
            ->assertOk()->assertSee('href="'.self::ZOOM_JOIN.'"', false);

        $ics = Ics::render($result['booking']->fresh(), $this->type, 'host@example.com');
        $this->assertStringContainsString('URL:'.self::ZOOM_JOIN."\r\n", $ics);
        $this->assertStringContainsString('LOCATION:', $ics);

        $feed = (new IcsFeed)->render();
        $this->assertStringContainsString('URL:'.self::ZOOM_JOIN."\r\n", $feed);

        $reminder = new BookingReminderMail($result['booking']->fresh(), $this->type);
        $this->assertSame(self::ZOOM_JOIN, $reminder->meetingUrl);
    }

    public function test_the_manage_page_says_the_link_follows_while_it_is_missing(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $result = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), [
            'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin',
        ]);

        $this->get(route('statamic-booking.native.manage', ['token' => $result['token']]))
            ->assertOk()->assertSee(__('statamic-booking::native.manage_link_pending'));
    }

    public function test_a_calendar_event_carries_the_zoom_link_as_its_location(): void
    {
        $this->google();
        $this->fakeZoom();
        $this->fakeGoogle(['id' => 'x']);

        $this->book();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), self::GOOGLE.'/calendars/primary/events')
            && ($request->data()['location'] ?? null) === self::ZOOM_JOIN
            && ! str_contains((string) json_encode($request->data()), 'conferenceData'));
    }

    // Google Meet

    public function test_a_meet_booking_asks_the_google_event_for_a_conference_and_reads_the_link(): void
    {
        $this->google();
        $this->fakeGoogle([
            'id' => 'x', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij',
            'conferenceData' => ['createRequest' => ['status' => ['statusCode' => 'success']]],
        ]);

        $booking = $this->book($this->type('google_meet'));

        $booking->refresh();
        $this->assertSame('https://meet.google.com/abc-defg-hij', $booking->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
        Http::assertSent(function (Request $request) use ($booking) {
            $data = $request->data();

            return $request->method() === 'POST'
                && str_contains($request->url(), 'conferenceDataVersion=1')
                && $data['conferenceData']['createRequest']['conferenceSolutionKey']['type'] === 'hangoutsMeet'
                && $data['conferenceData']['createRequest']['requestId'] === 'booking-'.$booking->external_id
                && ! array_key_exists('location', $data);
        });
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === 'https://meet.google.com/abc-defg-hij');
        Mail::assertNotQueued(MeetingLinkMail::class);
    }

    public function test_a_pending_meet_link_arrives_with_the_next_run_and_the_guest_gets_the_follow_up_mail(): void
    {
        $this->google();
        $this->fakeGoogle([
            'id' => 'x', 'conferenceData' => ['createRequest' => ['status' => ['statusCode' => 'pending']]],
        ]);
        $booking = $this->book($this->type('google_meet'));
        $this->assertNull($booking->fresh()->meeting_url);
        $this->assertSame('pending', $this->state($booking)['status']);

        $this->fakeGoogle([
            'id' => 'x', 'conferenceData' => ['createRequest' => ['status' => ['statusCode' => 'success']],
                'entryPoints' => [['entryPointType' => 'phone', 'uri' => 'tel:+49'], ['entryPointType' => 'video', 'uri' => 'https://meet.google.com/zzz-yyyy-xxx']]],
        ]);
        Artisan::call('statamic:booking:conferences');

        $this->assertSame('https://meet.google.com/zzz-yyyy-xxx', $booking->fresh()->meeting_url);
        Mail::assertQueued(MeetingLinkMail::class, 1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/events/'));
    }

    public function test_meet_without_a_google_target_runs_without_a_link_and_says_why(): void
    {
        $this->microsoft();
        $this->fakeGraph([[self::GRAPH, ['id' => 'event-1']]]);

        $booking = $this->book($this->type('google_meet'));

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->meeting_url);
        $this->assertSame('failed', $this->state($booking)['status']);
        $this->assertSame('no_google_target', $this->state($booking)['error']);
        Mail::assertQueued(ConferenceFailedMail::class, 1);
    }

    public function test_a_google_outage_leaves_the_meet_booking_standing(): void
    {
        $this->google();
        $this->fakeGoogle(fn () => Http::response(['error' => ['message' => 'down', 'errors' => [['reason' => 'backendError']]]], 500));

        $booking = $this->book($this->type('google_meet'));

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->meeting_url);
        $this->assertSame('pending', $this->state($booking)['status']);
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === null);
    }

    public function test_a_meet_link_that_never_comes_is_given_up_after_three_hours_and_the_host_is_told(): void
    {
        $this->google();
        $this->fakeGoogle(['id' => 'x', 'conferenceData' => ['createRequest' => ['status' => ['statusCode' => 'pending']]]]);
        $booking = $this->book($this->type('google_meet'));

        $this->travel(4)->hours();
        Artisan::call('statamic:booking:conferences');

        $this->assertSame('failed', $this->state($booking)['status']);
        $this->assertSame('timeout', $this->state($booking)['error']);
        Mail::assertQueued(ConferenceFailedMail::class, 1);
    }

    // Microsoft Teams

    public function test_a_teams_booking_asks_graph_for_an_online_meeting_and_reads_the_join_link(): void
    {
        $this->microsoft();
        $this->fakeGraph([
            ['/me/calendars/', ['id' => 'event-1']],
            ['/me/events/', ['isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/abc']]],
        ]);

        $booking = $this->book($this->type('teams'));

        $this->assertSame('https://teams.microsoft.com/l/meetup-join/abc', $booking->fresh()->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && ($request->data()['isOnlineMeeting'] ?? null) === true
            && ($request->data()['onlineMeetingProvider'] ?? null) === 'teamsForBusiness'
            && $request->data()['location']['displayName'] === '');
        Mail::assertQueued(BookingConfirmationMail::class, fn ($mail) => $mail->location === 'https://teams.microsoft.com/l/meetup-join/abc');
    }

    public function test_teams_without_a_microsoft_target_and_graph_answers_without_a_meeting_are_visible_failures(): void
    {
        $this->google();
        $this->fakeGoogle(['id' => 'x']);
        $first = $this->book($this->type('teams'));
        $this->assertSame('no_microsoft_target', $this->state($first)['error']);
        $this->assertSame(Booking::STATUS_BOOKED, $first->fresh()->status);

        GoogleCalendarEntry::query()->update(['is_target' => false]);
        $this->microsoft();
        $this->fakeGraph([
            ['/me/calendars/', ['id' => 'event-1']],
            ['/me/events/', ['isOnlineMeeting' => false, 'onlineMeeting' => null]],
        ]);
        $second = $this->book($this->type('teams'), '2026-12-08T12:00:00Z');

        $this->assertNull($second->fresh()->meeting_url);
        $this->assertSame('teams_unavailable', $this->state($second)['error']);
        $this->assertSame(Booking::STATUS_BOOKED, $second->fresh()->status);
    }

    public function test_a_confirmed_request_adds_the_conference_to_the_event_that_was_written_while_it_was_tentative(): void
    {
        $this->google();
        $this->fakeGoogle(function (Request $request) {
            $meet = str_contains((string) json_encode($request->data()), 'hangoutsMeet');

            return Http::response($meet && $request->method() !== 'GET' ? ['id' => 'x', 'hangoutLink' => 'https://meet.google.com/aaa-bbbb-ccc'] : ['id' => 'x']);
        });
        $booking = $this->book($this->type('google_meet', ['requires_confirmation' => true]));
        $this->assertNull($booking->fresh()->meeting_url);
        Http::assertNotSent(fn (Request $request) => str_contains((string) json_encode($request->data()), 'hangoutsMeet'));

        app(BookingService::class)->confirm($booking);

        $this->assertSame('https://meet.google.com/aaa-bbbb-ccc', $booking->fresh()->meeting_url);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && str_contains((string) json_encode($request->data()), 'hangoutsMeet'));
    }

    public function test_a_confirmed_request_turns_the_outlook_event_into_a_teams_meeting(): void
    {
        $this->microsoft();
        $this->fakeGraph([
            ['/me/calendars/', ['id' => 'event-1']],
            ['/me/events/', function (Request $request) {
                static $patched = false;
                if ($request->method() === 'PATCH' && ($request->data()['isOnlineMeeting'] ?? false)) {
                    $patched = true;
                }

                return Http::response($patched ? ['isOnlineMeeting' => true, 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/late']] : ['isOnlineMeeting' => false]);
            }],
        ]);
        $booking = $this->book($this->type('teams', ['requires_confirmation' => true]));
        $this->assertNull($booking->fresh()->meeting_url);
        Http::assertNotSent(fn (Request $request) => isset($request->data()['isOnlineMeeting']));

        app(BookingService::class)->confirm($booking);

        $this->assertSame('https://teams.microsoft.com/l/meetup-join/late', $booking->fresh()->meeting_url);
    }

    // The promise: everything after the commit

    public function test_nothing_goes_out_before_the_booking_is_committed(): void
    {
        $this->fakeZoom();

        DB::transaction(function (): void {
            $this->book();
            $this->assertSame([], $this->zoomCalls);
            Http::assertNothingSent();
        });

        $this->assertSame(1, $this->zoomCount('POST'));
    }

    public function test_the_immediate_attempt_has_a_time_budget(): void
    {
        $this->assertSame(10, ConferenceBudget::timeout(10));

        $inside = ConferenceBudget::within(5, fn () => ConferenceBudget::timeout(10));
        $this->assertLessThanOrEqual(5, $inside);
        $this->assertGreaterThanOrEqual(1, $inside);
        $this->assertFalse(ConferenceBudget::active());

        $this->expectException(ConferenceBudgetExceeded::class);
        ConferenceBudget::within(1, function (): void {
            usleep(1_200_000);
            ConferenceBudget::timeout(10);
        });
    }

    public function test_every_provider_call_in_the_immediate_attempt_is_limited_to_the_budget(): void
    {
        config(['statamic-booking.native.zoom.timeout_seconds' => 60]);
        $this->fakeZoom();

        $this->book();

        // Token and meeting call both went out with a timeout of at most five seconds.
        $this->assertSame(5, ConferenceBudget::within(5, fn () => ConferenceBudget::timeout(60)));
        $this->assertSame(1, $this->zoomCount('POST'));
    }

    // The form

    private function signIn(): void
    {
        config(['statamic.editions.pro' => true]);
        $role = Role::make('conference-test-'.uniqid())->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    public function test_the_form_offers_the_providers_warns_about_missing_setup_and_checks_the_fixed_link(): void
    {
        $this->signIn();
        config(['statamic-booking.native.zoom.client_id' => '']);

        $form = $this->getJson('/cp/booking/event-types/create')->assertOk();
        $json = (string) json_encode($form->json());
        foreach (['zoom', 'google_meet', 'teams', 'link', 'none'] as $option) {
            $this->assertStringContainsString('"'.$option.'"', $json);
        }
        $this->assertStringContainsString('BOOKING_ZOOM_ACCOUNT_ID', $json);
        $this->assertStringContainsString('Google Meet needs a Google calendar', $json);
        $this->assertStringContainsString('Teams needs a Microsoft 365 calendar', $json);

        $data = [
            'title' => 'Call', 'handle' => 'call', 'location_type' => 'phone', 'location_value' => '',
            'conference_provider' => 'link', 'currency' => 'EUR', 'duration_minutes' => 30, 'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0, 'min_notice_minutes' => 0, 'max_days_ahead' => 30, 'cancel_cutoff_hours' => 24,
            'requires_confirmation' => false, 'active' => true,
        ];
        $this->postJson('/cp/booking/event-types', $data)->assertStatus(422)->assertJsonValidationErrors('conference_provider');

        $this->postJson('/cp/booking/event-types', ['conference_provider' => 'zoom'] + $data)->assertOk();
        $this->assertSame('zoom', EventType::query()->where('handle', 'call')->value('conference_provider'));
    }

    // Review round 1

    public function test_a_lost_create_answer_is_found_again_by_its_agenda_and_never_becomes_a_second_meeting(): void
    {
        Log::spy();
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? throw new ConnectionException('timeout after Zoom made it') : null);
        $booking = $this->book();
        $this->assertNull($booking->fresh()->meeting_url);
        $this->assertArrayHasKey('creating_at', $this->state($booking), 'written before the call');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['booking_external_id'] ?? null) === $booking->external_id)->atLeast()->once();

        $agenda = 'statamic-booking:'.$booking->external_id;
        $this->fakeZoom(function (string $method, string $path) use ($agenda) {
            if ($method === 'GET' && str_ends_with($path, '/meetings')) {
                return Http::response(['meetings' => [
                    ['id' => 1, 'agenda' => 'statamic-booking:someone-else', 'join_url' => 'https://zoom.example.com/j/1'],
                    ['id' => 555000111222, 'agenda' => $agenda, 'join_url' => self::ZOOM_JOIN],
                ]]);
            }

            return null;
        });
        Artisan::call('statamic:booking:conferences');

        $booking->refresh();
        $this->assertSame(0, $this->zoomCount('POST'), 'the meeting that exists is taken over');
        $this->assertSame('555000111222', $this->state($booking)['id']);
        $this->assertArrayNotHasKey('creating_at', $this->state($booking));
        $this->assertSame(self::ZOOM_JOIN, $booking->meeting_url);
        $this->assertSame('ok', $this->state($booking)['status']);
        $this->assertSame(1, $this->zoomCount('PATCH'), 'brought up to date with the booking as it is now');
        Mail::assertQueued(MeetingLinkMail::class, 1);
    }

    public function test_a_lost_create_answer_without_a_meeting_in_the_list_makes_a_new_one_and_a_clean_refusal_leaves_no_marker(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? throw new ConnectionException('timeout') : null);
        $booking = $this->book();

        $this->fakeZoom(fn (string $method, string $path) => $method === 'GET' ? Http::response(['meetings' => [], 'next_page_token' => '']) : null);
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('GET'));
        $this->assertSame(1, $this->zoomCount('POST'));
        $this->assertSame('123456789012', $this->state($booking)['id']);

        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response(['message' => 'no'], 400) : null);
        $refused = $this->book(time: '2026-12-08T12:00:00Z');
        $this->assertArrayNotHasKey('creating_at', $this->state($refused));
    }

    public function test_the_meeting_list_is_read_page_by_page_and_a_refused_list_falls_back_to_a_new_meeting(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? throw new ConnectionException('timeout') : null);
        $booking = $this->book();
        $agenda = 'statamic-booking:'.$booking->external_id;

        $pages = 0;
        $this->fakeZoom(function (string $method) use (&$pages, $agenda) {
            if ($method !== 'GET') {
                return null;
            }

            return ++$pages === 1
                ? Http::response(['meetings' => [], 'next_page_token' => 'page-2'])
                : Http::response(['meetings' => [['id' => 77, 'agenda' => $agenda, 'join_url' => self::ZOOM_JOIN]]]);
        });
        $found = app(ZoomClient::class)->findMeetingByAgenda($agenda);
        $this->assertSame(['id' => '77', 'join_url' => self::ZOOM_JOIN], $found);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'next_page_token=page-2'));

        // The app may not read the list (scope missing): a warning and a new meeting, not a job that never ends.
        $this->fakeZoom(fn (string $method) => $method === 'GET' ? Http::response(['code' => 4711, 'message' => 'Invalid access token, does not contain scopes'], 401) : null);
        Log::spy();
        Artisan::call('statamic:booking:conferences');
        $this->assertSame(1, $this->zoomCount('POST'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains((string) $message, 'meeting list could not be read'))->once();
    }

    public function test_cancelling_after_a_lost_create_answer_deletes_the_meeting_that_may_exist(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? throw new ConnectionException('timeout') : null);
        $booking = $this->book();
        $agenda = 'statamic-booking:'.$booking->external_id;

        $this->fakeZoom(fn (string $method, string $path) => $method === 'GET' ? Http::response(['meetings' => [['id' => 99, 'agenda' => $agenda, 'join_url' => self::ZOOM_JOIN]]]) : null);
        app(BookingService::class)->cancelByHost($booking);

        $this->assertSame(0, $this->zoomCount('POST'));
        $this->assertSame(1, $this->zoomCount('DELETE'));
        $this->assertArrayNotHasKey('creating_at', $this->state($booking));
    }

    public function test_the_cancellation_calendar_file_is_newer_than_every_link_mail(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $booking = $this->book();
        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');
        $this->assertSame(1, $this->state($booking)['links']);

        app(BookingService::class)->cancelByHost($booking);

        Mail::assertQueued(BookingCancelledMail::class, function (BookingCancelledMail $mail) {
            $ics = (fn () => $this->calendarData)->call($mail);

            return str_contains($ics, 'METHOD:CANCEL') && str_contains($ics, "SEQUENCE:2\r\n");
        });
        $this->assertSame(1, Conference::sequence($booking->fresh()));
        $this->assertSame(2, Conference::sequence($booking->fresh(), cancellation: true));
    }

    public function test_a_zoom_refusal_is_tried_again_after_a_pause_and_the_host_is_told_only_once(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response(['message' => 'Invalid access token.'], 401) : null);
        $booking = $this->book();
        $this->assertSame('zoom_rejected', $this->state($booking)['error']);
        $this->assertContains('zoom_rejected', Conference::SETUP_ERRORS);

        // Too early: not tried.
        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');
        $this->assertSame(0, $this->zoomCount('POST'));

        // Mended in Zoom, an hour later the catch-up makes the meeting.
        $this->travel(61)->minutes();
        Artisan::call('statamic:booking:conferences');

        $booking->refresh();
        $this->assertSame('ok', $this->state($booking)['status']);
        $this->assertSame(self::ZOOM_JOIN, $booking->meeting_url);
        Mail::assertQueued(ConferenceFailedMail::class, 1);
        Mail::assertQueued(MeetingLinkMail::class, 1);
    }

    public function test_a_still_broken_zoom_does_not_mail_the_host_again_with_every_retry(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response(['message' => 'nope'], 403) : null);
        $booking = $this->book();

        foreach ([1, 2, 3] as $_) {
            $this->travel(61)->minutes();
            Artisan::call('statamic:booking:conferences');
        }

        $this->assertSame('zoom_rejected', $this->state($booking)['error']);
        $this->assertSame(4, $this->zoomCount('POST'));
        Mail::assertQueued(ConferenceFailedMail::class, 1);
    }

    public function test_the_catch_up_does_not_pile_up_jobs_for_one_booking(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $booking = $this->book();

        Queue::fake();
        foreach ([1, 2, 3] as $_) {
            Artisan::call('statamic:booking:conferences');
        }

        Queue::assertPushed(SyncZoomMeeting::class, 1);
        $this->assertSame($booking->external_id, (new SyncZoomMeeting($booking->external_id))->uniqueId());
    }

    public function test_a_job_that_only_waited_for_the_lock_is_not_declared_failed(): void
    {
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $booking = $this->book();
        $job = new SyncZoomMeeting($booking->external_id);

        $this->assertTrue($job->retryUntil() > now());
        $this->assertFalse(property_exists($job, 'tries'));

        $job->failed(new MaxAttemptsExceededException('has been attempted too many times'));
        $this->assertSame('pending', $this->state($booking)['status']);

        $job->failed(new ZoomException('Zoom: HTTP 500', retryable: true, status: 500));
        $this->assertSame('failed', $this->state($booking)['status']);
    }

    public function test_a_zoom_link_made_after_the_calendar_event_was_written_reaches_the_event(): void
    {
        $this->google();
        $this->fakeGoogle(['id' => 'x']);
        $this->fakeZoom(fn (string $method) => $method === 'POST' ? Http::response([], 500) : null);
        $booking = $this->book();
        Http::assertNotSent(fn (Request $request) => ($request->data()['location'] ?? null) === self::ZOOM_JOIN);

        // The calendar job ran before the immediate attempt got its link.
        $this->fakeZoom();
        ImmediateAttempt::run($booking->fresh());

        $this->assertSame(self::ZOOM_JOIN, $booking->fresh()->meeting_url);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), self::GOOGLE.'/calendars/primary/events')
            && ($request->data()['location'] ?? null) === self::ZOOM_JOIN);
    }

    public function test_a_conference_state_that_cannot_be_saved_is_an_error_not_a_silent_success(): void
    {
        $booking = $this->book($this->type(null));
        Booking::updating(fn () => false);

        $this->expectException(RuntimeException::class);
        Conference::record($booking, ['provider' => 'zoom', 'status' => 'pending']);
    }

    public function test_a_cancelled_booking_keeps_getting_its_meeting_deleted_long_after_the_appointment(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        $this->fakeZoom(fn (string $method) => $method === 'DELETE' ? Http::response([], 503) : null);
        app(BookingService::class)->cancelByHost($booking);

        $this->travel(40)->days();
        $this->fakeZoom();
        Artisan::call('statamic:booking:conferences');

        $this->assertSame(1, $this->zoomCount('DELETE'));
        $this->assertArrayNotHasKey('id', $this->state($booking));
    }

    public function test_pruning_names_the_zoom_meetings_it_leaves_behind_and_never_the_link(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        $this->fakeZoom(fn (string $method) => $method === 'DELETE' ? Http::response([], 503) : null);
        app(BookingService::class)->cancelByHost($booking);
        config(['statamic-booking.keep_days' => 1]);
        $this->travel(10)->days();
        Log::spy();

        Artisan::call('statamic:booking:prune');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['zoom_meeting_id'] ?? null) === '123456789012'
            && ($context['booking_external_id'] ?? null) === $booking->external_id
            && ! str_contains((string) json_encode($context), 'zoom.example.com'))->once();
        $this->assertNull(Booking::query()->where('external_id', $booking->external_id)->first());
    }

    public function test_the_budget_hands_out_the_last_fraction_of_a_second_instead_of_a_whole_one(): void
    {
        $left = ConferenceBudget::within(1, function () {
            usleep(600_000);

            return ConferenceBudget::timeout(10);
        });

        $this->assertIsFloat($left);
        $this->assertGreaterThan(0.0, $left);
        $this->assertLessThan(0.5, $left);
    }

    public function test_a_teams_meeting_graph_refuses_to_add_ends_as_teams_unavailable(): void
    {
        $this->microsoft();
        $this->fakeGraph([
            ['/me/calendars/', ['id' => 'event-1']],
            ['/me/events/', fn (Request $request) => $request->method() === 'PATCH' && isset($request->data()['isOnlineMeeting'])
                ? Http::response(['error' => ['code' => 'ErrorInvalidRequest']], 400)
                : Http::response(['isOnlineMeeting' => false])],
        ]);
        $booking = $this->book($this->type('teams', ['requires_confirmation' => true]));

        app(BookingService::class)->confirm($booking);

        $this->assertSame('teams_unavailable', $this->state($booking)['error']);
        $this->assertSame('failed', $this->state($booking)['status']);
        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
    }

    public function test_pruning_a_booking_takes_its_meeting_state_with_it(): void
    {
        $this->fakeZoom();
        $booking = $this->book();
        config(['statamic-booking.keep_days' => 1]);

        $this->travel(10)->days();
        Artisan::call('statamic:booking:prune');

        $this->assertNull(Booking::query()->where('external_id', $booking->external_id)->first());
    }
}

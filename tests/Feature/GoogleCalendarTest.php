<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleAlert;
use Goldnead\StatamicBooking\Native\Google\GoogleBusySource;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Google\GoogleEventSync;
use Goldnead\StatamicBooking\Native\Google\GoogleHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleSync;
use Goldnead\StatamicBooking\Native\Google\SyncGoogleEvent;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * Google Calendar over OAuth: busy times in, events out, and the rule that a
 * Google problem never turns a committed booking into an error.
 *
 * No test talks to Google; `Http::fake` stands in and `preventStrayRequests`
 * makes an unplanned call fail loudly.
 */
class GoogleCalendarTest extends TestCase
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API = 'https://www.googleapis.com/calendar/v3';

    private EventType $type;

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
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung',
            'title' => 'Erstgespräch',
            'duration_minutes' => 30,
            'min_notice_minutes' => 60,
            'slot_interval_minutes' => 15,
            'location_value' => 'https://meeting.example.com',
        ]);
        Http::preventStrayRequests();
    }

    /** @param array<string, mixed> $values */
    private function connection(array $values = []): GoogleConnection
    {
        return GoogleConnection::create($values + [
            'access_token' => 'ya29.access',
            'access_expires_at' => now()->addHour(),
            'refresh_token' => '1//refresh',
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS,
            'fetched_at' => now(),
            'busy' => [],
            'connected_at' => now(),
        ]);
    }

    private function book(string $time = '2026-12-08T10:00:00Z'): Booking
    {
        return app(BookingService::class)->book($this->type, CarbonImmutable::parse($time), [
            'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin',
        ])['booking'];
    }

    /** @return array<string, mixed> */
    private function freeBusy(array $busy = []): array
    {
        return ['kind' => 'calendar#freeBusy', 'calendars' => ['primary' => ['busy' => $busy]]];
    }

    private function fakeEvents(int $status = 200): void
    {
        Http::fake([
            self::API.'/calendars/*' => Http::response($status >= 400 ? ['error' => ['code' => $status, 'message' => 'nope', 'errors' => [['reason' => 'backendError']]]] : ['id' => 'x'], $status),
        ]);
    }

    private function sentTo(string $method, string $needle): ?Request
    {
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === $method && str_contains($request->url(), $needle)) {
                return $request;
            }
        }

        return null;
    }

    // Tokens

    public function test_tokens_are_encrypted_at_rest_and_never_serialised(): void
    {
        $connection = $this->connection();

        $raw = DB::table($connection->getTable())->first();
        $this->assertNotSame('ya29.access', $raw->access_token);
        $this->assertNotSame('1//refresh', $raw->refresh_token);
        $this->assertStringNotContainsString('1//refresh', (string) json_encode($raw));
        $this->assertSame('1//refresh', $connection->fresh()->refresh_token);
        $this->assertArrayNotHasKey('refresh_token', $connection->toArray());
        $this->assertArrayNotHasKey('access_token', $connection->toArray());
    }

    public function test_the_authorisation_request_asks_for_the_two_documented_scopes_and_a_refresh_token(): void
    {
        $url = app(GoogleClient::class)->authorizationUrl('state-123');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        $this->assertSame('client-id.apps.googleusercontent.com', $query['client_id']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('state-123', $query['state']);
        $this->assertSame(
            'https://www.googleapis.com/auth/calendar.freebusy https://www.googleapis.com/auth/calendar.events.owned',
            $query['scope'],
        );
        $this->assertSame(cp_route('booking.google.callback'), $query['redirect_uri']);
    }

    public function test_an_expired_access_token_is_refreshed_before_the_call(): void
    {
        $connection = $this->connection(['access_expires_at' => now()->subMinute(), 'fetched_at' => null]);
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'ya29.new', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
        ]);

        $this->assertTrue(app(GoogleSync::class)->refresh($connection));

        $token = $this->sentTo('POST', 'oauth2.googleapis.com/token');
        $this->assertSame('refresh_token', $token->data()['grant_type']);
        $this->assertSame('1//refresh', $token->data()['refresh_token']);
        $this->assertSame('Bearer ya29.new', $this->sentTo('POST', '/freeBusy')->header('Authorization')[0]);
        $this->assertSame('ya29.new', $connection->fresh()->access_token);
        $this->assertSame('1//refresh', $connection->fresh()->refresh_token);
    }

    public function test_a_refresh_token_google_rejects_needs_a_new_consent(): void
    {
        $connection = $this->connection(['access_expires_at' => now()->subMinute(), 'fetched_at' => null]);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

        $this->assertFalse(app(GoogleSync::class)->refresh($connection));

        $connection->refresh();
        $this->assertSame(GoogleConnection::STATUS_REAUTH, $connection->status);
        $this->assertNull($connection->access_token);
        $this->assertSame(GoogleHealth::REAUTH, GoogleHealth::reason($connection));
        $this->assertTrue(GoogleHealth::blocking());
        $this->assertTrue(FeedHealth::anyBlocking());
        // Nothing is retried against Google while the connection is in this state.
        Http::assertSentCount(1);
        $this->assertFalse(app(GoogleSync::class)->refresh($connection));
        Http::assertSentCount(1);
    }

    // Reading

    public function test_busy_times_from_google_close_the_slots_they_cover(): void
    {
        $connection = $this->connection(['fetched_at' => null]);
        Http::fake([self::API.'/freeBusy' => Http::response($this->freeBusy([
            ['start' => '2026-12-08T09:00:00Z', 'end' => '2026-12-08T10:00:00Z'],
        ]))]);

        $this->assertTrue(app(GoogleSync::class)->refresh($connection));

        $request = $this->sentTo('POST', '/freeBusy');
        $this->assertSame('primary', $request->data()['items'][0]['id']);
        $this->assertSame('Bearer ya29.access', $request->header('Authorization')[0]);
        $this->assertNotNull($connection->fresh()->fetched_at);

        $slots = app(SlotFinder::class);
        $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T09:30:00Z')));
        $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z')));
    }

    public function test_a_calendar_error_in_the_answer_is_a_failure_and_not_an_empty_calendar(): void
    {
        $connection = $this->connection(['fetched_at' => null]);
        Http::fake([self::API.'/freeBusy' => Http::response(['calendars' => ['primary' => ['errors' => [['domain' => 'global', 'reason' => 'notFound']], 'busy' => []]]])]);

        $this->assertFalse(app(GoogleSync::class)->refresh($connection));

        $connection->refresh();
        $this->assertNull($connection->fetched_at);
        $this->assertStringContainsString('notFound', (string) $connection->last_error);
    }

    public function test_a_failed_refresh_keeps_the_cached_times_until_they_are_too_old(): void
    {
        $connection = $this->connection([
            'fetched_at' => now()->subMinutes(30),
            'busy' => [['2026-12-08T09:00:00Z', '2026-12-08T10:00:00Z']],
        ]);
        Http::fake([self::API.'/freeBusy' => Http::response(['error' => ['code' => 503, 'message' => 'down']], 503)]);

        $this->assertFalse(app(GoogleSync::class)->refresh($connection));

        $this->assertNull(GoogleHealth::reason($connection->fresh()));
        $this->assertCount(1, app(GoogleBusySource::class)->busy(CarbonImmutable::parse('2026-12-08T00:00:00Z'), CarbonImmutable::parse('2026-12-09T00:00:00Z')));

        $this->travel(7)->hours();
        $this->assertSame(GoogleHealth::STALE, GoogleHealth::reason($connection->fresh()));
    }

    public function test_an_unhealthy_connection_blocks_every_slot_like_a_broken_feed_and_ignore_lifts_it(): void
    {
        $this->connection(['fetched_at' => null]);
        $monday = CarbonImmutable::parse('2026-12-08');

        $this->assertSame([], app(SlotFinder::class)->slots($this->type, $monday, $monday));
        $this->assertTrue(FeedHealth::anyBlocking());
        $this->assertSame(GoogleHealth::NEVER_FETCHED, GoogleHealth::reason(GoogleConnection::current()));

        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->assertNotSame([], app(SlotFinder::class)->slots($this->type, $monday, $monday));
        $this->assertFalse(FeedHealth::anyBlocking());
    }

    public function test_a_connection_that_only_writes_cannot_be_unhealthy(): void
    {
        $this->connection(['read_busy' => false, 'fetched_at' => null]);

        $this->assertNull(GoogleHealth::reason(GoogleConnection::current()));
        $this->assertFalse(FeedHealth::anyBlocking());
        $this->assertSame([], app(GoogleBusySource::class)->busy(CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-09')));
    }

    public function test_the_host_is_told_once_when_google_closes_booking(): void
    {
        Mail::fake();
        $this->connection(['status' => GoogleConnection::STATUS_REAUTH]);

        app(GoogleAlert::class)->check();
        app(GoogleAlert::class)->check();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->label === 'Google Calendar' && $mail->hasTo('host@example.com'));
    }

    public function test_the_book_path_asks_google_again_when_the_copy_is_older_than_a_minute(): void
    {
        $this->connection(['fetched_at' => now()->subMinutes(5)]);
        Http::fake([
            self::API.'/freeBusy' => Http::response($this->freeBusy([['start' => '2026-12-08T10:00:00Z', 'end' => '2026-12-08T10:30:00Z']])),
            self::API.'/calendars/*' => Http::response(['id' => 'x']),
        ]);

        $this->expectException(SlotTakenException::class);
        $this->book('2026-12-08T10:00:00Z');
    }

    // Writing

    public function test_a_booking_becomes_an_event_without_inviting_the_guest(): void
    {
        $this->connection();
        $this->fakeEvents();

        $booking = $this->book();

        $request = $this->sentTo('POST', '/calendars/primary/events');
        $this->assertNotNull($request);
        $this->assertStringContainsString('sendUpdates=none', $request->url());
        $body = $request->data();
        $this->assertSame(str_replace('-', '', $booking->external_id), $body['id']);
        $this->assertSame('Erstgespräch with Maria', $body['summary']);
        $this->assertSame('2026-12-08T10:00:00Z', $body['start']['dateTime']);
        $this->assertSame('2026-12-08T10:30:00Z', $body['end']['dateTime']);
        $this->assertSame('confirmed', $body['status']);
        $this->assertSame('transparent', $body['transparency']);
        $this->assertSame('https://meeting.example.com', $body['location']);
        $this->assertArrayNotHasKey('attendees', $body);
        $this->assertSame($booking->external_id, $body['extendedProperties']['private']['statamic_booking']);
        $this->assertSame(1, GoogleEvent::query()->where('booking_external_id', $booking->external_id)->count());
        $this->assertNull(GoogleConnection::current()->write_error);
    }

    public function test_mark_busy_makes_the_event_block_time_in_google(): void
    {
        config(['statamic-booking.native.google.mark_busy' => true]);
        $this->connection();
        $this->fakeEvents();

        $this->book();

        $this->assertSame('opaque', $this->sentTo('POST', '/calendars/primary/events')->data()['transparency']);
    }

    public function test_nothing_is_sent_without_a_connection_or_when_writing_is_off(): void
    {
        Http::fake();
        $this->book('2026-12-08T10:00:00Z');
        $this->connection(['write_events' => false]);
        $this->book('2026-12-08T11:00:00Z');

        Http::assertNothingSent();
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    public function test_cancelling_deletes_the_event_and_a_missing_event_is_fine(): void
    {
        $this->connection();
        $this->fakeEvents();
        $booking = $this->book();
        $mapping = GoogleEvent::query()->firstOrFail();

        Http::fake([self::API.'/calendars/*' => Http::response(['error' => ['code' => 410, 'message' => 'Resource has been deleted']], 410)]);
        app(BookingService::class)->cancelByHost($booking);

        $this->assertNotNull($this->sentTo('DELETE', '/calendars/primary/events/'.$mapping->google_event_id));
        $this->assertSame(0, GoogleEvent::query()->count());
        $this->assertNull(GoogleConnection::current()->write_error);
    }

    public function test_rescheduling_removes_the_old_event_and_creates_the_new_one(): void
    {
        $this->connection();
        $this->fakeEvents();
        $old = $this->book('2026-12-08T10:00:00Z');

        $new = app(BookingService::class)->reschedule($old, CarbonImmutable::parse('2026-12-09T10:00:00Z'))['booking'];

        $this->assertNotNull($this->sentTo('DELETE', '/events/'.str_replace('-', '', $old->external_id)));
        $created = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/events'))
            ->map(fn ($pair) => $pair[0]->data()['id'])->all();
        $this->assertContains(str_replace('-', '', $new->external_id), $created);
        $this->assertSame([$new->external_id], GoogleEvent::query()->pluck('booking_external_id')->all());
    }

    public function test_a_booking_that_waits_for_confirmation_is_a_tentative_event_and_confirming_updates_it(): void
    {
        $this->type->update(['requires_confirmation' => true]);
        $this->connection();
        $this->fakeEvents();
        $booking = $this->book();

        $created = $this->sentTo('POST', '/calendars/primary/events')->data();
        $this->assertSame('tentative', $created['status']);
        $this->assertStringStartsWith('(request)', $created['summary']);

        app(BookingService::class)->confirm($booking);

        $patch = $this->sentTo('PATCH', '/calendars/primary/events/'.str_replace('-', '', $booking->external_id));
        $this->assertSame('confirmed', $patch->data()['status']);
        $this->assertArrayNotHasKey('id', $patch->data());
    }

    public function test_held_expired_and_foreign_bookings_get_no_event(): void
    {
        $this->connection();
        $sync = app(GoogleEventSync::class);
        $base = [
            'endpoint' => 'native:beratung', 'external_id' => 'a1b2c3d4-0000-0000-0000-000000000001', 'event_type_id' => $this->type->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-08T10:00:00Z'), 'duration_minutes' => 30, 'name' => 'X', 'status' => Booking::STATUS_BOOKED,
        ];

        $this->assertNotNull($sync->payload(Booking::create($base)));
        foreach ([Booking::STATUS_HELD, Booking::STATUS_EXPIRED, Booking::STATUS_CANCELLED, Booking::STATUS_REJECTED] as $i => $status) {
            $this->assertNull($sync->payload(Booking::create(['status' => $status, 'external_id' => 'a1b2c3d4-0000-0000-0000-00000000010'.$i] + $base)), $status);
        }
        $this->assertNull($sync->payload(Booking::create(['endpoint' => 'beratung', 'event_type_id' => null, 'external_id' => 'cal-77'] + $base)));
    }

    public function test_a_google_outage_never_turns_a_committed_booking_into_an_error(): void
    {
        Log::spy();
        $this->connection();
        $this->fakeEvents(503);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame(0, GoogleEvent::query()->count());
        $this->assertNotNull(GoogleConnection::current()->write_error);
        $this->assertNotNull(GoogleConnection::current()->write_failed_at);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'could not be written to Google'))->once();
    }

    public function test_a_revoked_token_during_a_write_marks_the_connection_instead_of_failing(): void
    {
        $this->connection(['access_expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame(GoogleConnection::STATUS_REAUTH, GoogleConnection::current()->status);
    }

    public function test_the_event_is_written_only_after_the_booking_transaction_commits(): void
    {
        $this->connection();
        $this->fakeEvents();

        DB::beginTransaction();
        $this->book();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/events'));
        DB::commit();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/events'));
    }

    public function test_a_retried_insert_is_idempotent_because_google_answers_conflict(): void
    {
        $this->connection();
        Http::fake([
            self::API.'/calendars/primary/events?*' => Http::response(['error' => ['code' => 409, 'message' => 'The requested identifier already exists.']], 409),
            self::API.'/calendars/primary/events/*' => Http::response(['id' => 'x']),
        ]);

        $booking = $this->book();

        $this->assertNotNull($this->sentTo('PATCH', '/events/'.str_replace('-', '', $booking->external_id)));
        $this->assertSame(1, GoogleEvent::query()->count());
    }

    public function test_a_conflict_on_an_event_the_host_deleted_goes_in_under_a_fresh_id(): void
    {
        $this->connection();
        $calls = 0;
        Http::fake([
            self::API.'/calendars/primary/events?*' => function () use (&$calls) {
                return ++$calls === 1
                    ? Http::response(['error' => ['code' => 409, 'message' => 'The requested identifier already exists.']], 409)
                    : Http::response(['id' => 'fresh']);
            },
            self::API.'/calendars/primary/events/*' => Http::response(['error' => ['code' => 410, 'message' => 'Resource has been deleted']], 410),
        ]);

        $booking = $this->book();

        $this->assertSame(2, $calls);
        $this->assertSame(GoogleClient::eventId($booking->external_id, 1), GoogleEvent::query()->firstOrFail()->google_event_id);
        $this->assertNull(GoogleConnection::current()->write_error);
    }

    public function test_a_second_refused_token_asks_for_a_new_consent_instead_of_retrying_for_ever(): void
    {
        $this->connection();
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3600]),
            self::API.'/calendars/*' => Http::response(['error' => ['code' => 401, 'message' => 'Invalid Credentials']], 401),
        ]);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame(GoogleConnection::STATUS_REAUTH, GoogleConnection::current()->status);
    }

    public function test_a_missing_table_does_not_break_the_booking(): void
    {
        $this->connection();
        Schema::drop((new GoogleEvent)->getTable());
        Schema::drop((new GoogleConnection)->getTable());
        $known = new \ReflectionProperty(GoogleConnection::class, 'tableKnown');
        $known->setValue(null, false);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertNotEmpty(app(SlotFinder::class)->slots($this->type, CarbonImmutable::parse('2026-12-09T00:00:00Z'), CarbonImmutable::parse('2026-12-09T00:00:00Z')));
    }

    public function test_only_one_job_per_booking_runs_at_a_time(): void
    {
        $middleware = (new SyncGoogleEvent('abc'))->middleware();

        $this->assertCount(1, $middleware);
        $this->assertSame('abc', $middleware[0]->key);
    }

    public function test_the_job_retries_with_growing_pauses_and_rethrows_on_a_real_queue(): void
    {
        $job = new SyncGoogleEvent('x');
        $this->assertSame(6, $job->tries);
        $this->assertSame([30, 120, 600, 1800, 3600], $job->backoff());
    }

    public function test_the_scheduled_run_writes_what_the_queue_missed_and_then_stays_quiet(): void
    {
        $booking = $this->book();
        $this->assertSame(0, GoogleEvent::query()->count());

        $this->connection();
        Http::fake([
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
            self::API.'/calendars/*' => Http::response(['id' => 'x']),
        ]);

        $this->assertSame(0, Artisan::call('statamic:booking:google'));
        $this->assertSame([$booking->external_id], GoogleEvent::query()->pluck('booking_external_id')->all());

        Http::fake([self::API.'/freeBusy' => Http::response($this->freeBusy())]);
        Artisan::call('statamic:booking:google');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/events'));
    }

    // Control Panel

    private function signIn(string ...$permissions): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('google-test-'.uniqid())->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    public function test_the_screen_needs_the_setup_permission_and_never_shows_a_token(): void
    {
        $this->connection();
        $this->signIn();
        $this->getJson('/cp/booking/google')->assertForbidden();

        $this->signIn('manage booking setup');
        $this->get('/cp/booking/google')->assertOk()
            ->assertInertia(fn ($page) => $page->component('statamic-booking::Google/Index')
                ->where('connected', true)->where('configured', true)->where('calendarId', 'primary'))
            ->assertDontSee('ya29.access')->assertDontSee('1//refresh');
    }

    public function test_connect_goes_to_google_with_a_state_that_the_callback_checks(): void
    {
        $this->signIn('manage booking setup');

        $response = $this->get('/cp/booking/google/connect');
        $response->assertRedirectContains('https://accounts.google.com/o/oauth2/v2/auth?');
        $state = session('statamic-booking.google.state');
        $this->assertSame(40, strlen($state));

        Http::fake();
        $this->get('/cp/booking/google/callback?code=abc&state=wrong')->assertRedirect(cp_route('booking.google.index'));
        $this->assertNull(GoogleConnection::current());
        Http::assertNothingSent();
    }

    public function test_the_callback_stores_the_tokens_encrypted_and_reads_busy_times(): void
    {
        $this->signIn('manage booking setup');
        Http::fake([
            self::TOKEN_URL => Http::response([
                'access_token' => 'ya29.fresh', 'expires_in' => 3599, 'refresh_token' => '1//fresh', 'token_type' => 'Bearer',
                'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS,
            ]),
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
        ]);

        $this->withSession(['statamic-booking.google.state' => 'good-state'])
            ->get('/cp/booking/google/callback?code=the-code&state=good-state')
            ->assertRedirect(cp_route('booking.google.index'));

        $exchange = $this->sentTo('POST', 'oauth2.googleapis.com/token')->data();
        $this->assertSame('authorization_code', $exchange['grant_type']);
        $this->assertSame('the-code', $exchange['code']);
        $this->assertSame('client-secret', $exchange['client_secret']);

        $connection = GoogleConnection::current();
        $this->assertSame('1//fresh', $connection->refresh_token);
        $this->assertTrue($connection->read_busy);
        $this->assertTrue($connection->write_events);
        $this->assertNotNull($connection->fetched_at);
        $this->assertStringNotContainsString('1//fresh', (string) json_encode(DB::table($connection->getTable())->first()));
    }

    public function test_the_callback_only_uses_the_permissions_that_were_granted(): void
    {
        $this->signIn('manage booking setup');
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'a', 'expires_in' => 3599, 'refresh_token' => 'r', 'scope' => GoogleClient::SCOPE_FREEBUSY]),
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
        ]);

        $this->withSession(['statamic-booking.google.state' => 's'])->get('/cp/booking/google/callback?code=c&state=s');

        $connection = GoogleConnection::current();
        $this->assertTrue($connection->read_busy);
        $this->assertFalse($connection->write_events);
    }

    public function test_the_callback_refuses_an_answer_without_a_refresh_token(): void
    {
        $this->signIn('manage booking setup');
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'a', 'expires_in' => 3599, 'scope' => GoogleClient::SCOPE_FREEBUSY])]);

        $this->withSession(['statamic-booking.google.state' => 's'])->get('/cp/booking/google/callback?code=c&state=s');

        $this->assertNull(GoogleConnection::current());
    }

    public function test_the_callback_survives_a_user_who_said_no(): void
    {
        $this->signIn('manage booking setup');
        Http::fake();

        $this->withSession(['statamic-booking.google.state' => 's'])->get('/cp/booking/google/callback?error=access_denied&state=s')
            ->assertRedirect(cp_route('booking.google.index'));

        $this->assertNull(GoogleConnection::current());
        Http::assertNothingSent();
    }

    public function test_changing_the_calendar_forgets_the_copy_and_reads_the_new_one(): void
    {
        $this->signIn('manage booking setup');
        $this->connection(['busy' => [['2026-12-08T09:00:00Z', '2026-12-08T10:00:00Z']]]);
        Http::fake([self::API.'/freeBusy' => Http::response(['calendars' => ['team@example.com' => ['busy' => []]]])]);

        $this->patch('/cp/booking/google', ['calendar_id' => 'team@example.com', 'read_busy' => true, 'write_events' => true])->assertRedirect();

        $connection = GoogleConnection::current();
        $this->assertSame('team@example.com', $connection->calendar_id);
        $this->assertSame([], $connection->busy);
        $this->assertSame('team@example.com', $this->sentTo('POST', '/freeBusy')->data()['items'][0]['id']);
    }

    public function test_disconnecting_revokes_the_token_and_drops_everything_stored(): void
    {
        $this->signIn('manage booking setup');
        $this->connection();
        GoogleEvent::create(['booking_external_id' => 'x', 'google_event_id' => 'y', 'calendar_id' => 'primary', 'state_hash' => 'h']);
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response([], 200)]);

        $this->delete('/cp/booking/google')->assertRedirect(cp_route('booking.google.index'));

        $revoke = $this->sentTo('POST', 'oauth2.googleapis.com/revoke');
        $this->assertSame('1//refresh', $revoke->data()['token']);
        $this->assertNull(GoogleConnection::current());
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    public function test_switching_on_a_permission_google_did_not_grant_is_refused(): void
    {
        $this->signIn('manage booking setup');
        $this->connection(['scope' => GoogleClient::SCOPE_FREEBUSY, 'write_events' => false]);
        Http::fake();

        $this->patch('/cp/booking/google', ['calendar_id' => 'primary', 'read_busy' => true, 'write_events' => true])
            ->assertRedirect()->assertSessionHas('error');

        $this->assertFalse(GoogleConnection::current()->write_events);
    }

    public function test_saving_does_not_toast_green_while_google_answers_with_an_error(): void
    {
        $this->signIn('manage booking setup');
        $this->connection();
        Http::fake([self::API.'/freeBusy' => Http::response(['error' => ['code' => 403, 'message' => 'Calendar API has not been used in project', 'errors' => [['reason' => 'accessNotConfigured']]]], 403)]);

        $this->patch('/cp/booking/google', ['calendar_id' => 'team@example.com', 'read_busy' => true, 'write_events' => true])
            ->assertRedirect()->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_disconnecting_says_so_when_google_did_not_revoke(): void
    {
        $this->signIn('manage booking setup');
        $this->connection();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response([], 400)]);

        $this->delete('/cp/booking/google')->assertRedirect()->assertSessionHas('info')->assertSessionMissing('success');

        $this->assertNull(GoogleConnection::current());
    }

    public function test_disconnecting_works_even_when_google_cannot_be_reached(): void
    {
        $this->signIn('manage booking setup');
        $this->connection();
        Http::fake(['https://oauth2.googleapis.com/revoke' => fn () => throw new ConnectionException('down')]);

        $this->delete('/cp/booking/google')->assertRedirect();

        $this->assertNull(GoogleConnection::current());
    }

    public function test_every_write_route_needs_the_setup_permission(): void
    {
        $this->connection();
        $this->signIn('access bookings utility', 'manage bookings');
        Http::fake();

        $this->patchJson('/cp/booking/google', ['calendar_id' => 'x', 'read_busy' => true, 'write_events' => true])->assertForbidden();
        $this->postJson('/cp/booking/google/resync')->assertForbidden();
        $this->deleteJson('/cp/booking/google')->assertForbidden();
        $this->getJson('/cp/booking/google/connect')->assertForbidden();
        $this->getJson('/cp/booking/google/callback')->assertForbidden();
        $this->assertNotNull(GoogleConnection::current());
    }
}

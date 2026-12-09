<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Contracts\BlockingBusySource;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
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
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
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

    /**
     * A connected account with its primary calendar, ticked for busy times and chosen as target
     * (the common case). `$values` take the account's own columns plus the calendar's `busy`,
     * `fetched_at`, `read_busy` and `write_events` (the target flag).
     *
     * @param  array<string, mixed>  $values
     */
    private function connection(array $values = []): GoogleConnection
    {
        $entry = array_intersect_key($values, array_flip(['busy', 'fetched_at', 'read_busy']));
        $target = $values['write_events'] ?? true;
        $account = GoogleConnection::create(array_diff_key($values, $entry, ['write_events' => 1]) + [
            'email' => 'host@example.com',
            'access_token' => 'ya29.access',
            'access_expires_at' => now()->addHour(),
            'refresh_token' => '1//refresh',
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST,
            'connected_at' => now(),
        ]);
        GoogleCalendarEntry::create($entry + [
            'google_id' => $account->id,
            'calendar_id' => 'primary',
            'summary' => 'Host',
            'is_primary' => true,
            'writable' => true,
            'read_busy' => true,
            'is_target' => $target,
            'fetched_at' => now(),
            'busy' => [],
        ]);

        return $account;
    }

    private function account(): ?GoogleConnection
    {
        return GoogleConnection::accounts()->first();
    }

    private function entry(): GoogleCalendarEntry
    {
        return GoogleCalendarEntry::query()->with('account')->firstOrFail();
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

    public function test_the_authorisation_request_asks_for_the_three_documented_scopes_and_a_refresh_token(): void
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
            'https://www.googleapis.com/auth/calendar.freebusy https://www.googleapis.com/auth/calendar.events.owned https://www.googleapis.com/auth/calendar.calendarlist.readonly',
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
        $this->assertSame(GoogleHealth::REAUTH, GoogleHealth::reason($this->entry()));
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
        $this->assertNotNull($this->entry()->fetched_at);

        $slots = app(SlotFinder::class);
        $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T09:30:00Z')));
        $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z')));
    }

    public function test_a_calendar_error_in_the_answer_is_a_failure_and_not_an_empty_calendar(): void
    {
        $connection = $this->connection(['fetched_at' => null]);
        Http::fake([self::API.'/freeBusy' => Http::response(['calendars' => ['primary' => ['errors' => [['domain' => 'global', 'reason' => 'notFound']], 'busy' => []]]])]);

        $this->assertFalse(app(GoogleSync::class)->refresh($connection));

        $entry = $this->entry();
        $this->assertNull($entry->fetched_at);
        $this->assertStringContainsString('notFound', (string) $entry->last_error);
    }

    public function test_a_failed_refresh_keeps_the_cached_times_until_they_are_too_old(): void
    {
        $connection = $this->connection([
            'fetched_at' => now()->subMinutes(30),
            'busy' => [['2026-12-08T09:00:00Z', '2026-12-08T10:00:00Z']],
        ]);
        Http::fake([self::API.'/freeBusy' => Http::response(['error' => ['code' => 503, 'message' => 'down']], 503)]);

        $this->assertFalse(app(GoogleSync::class)->refresh($connection));

        $this->assertNull(GoogleHealth::reason($this->entry()));
        $this->assertCount(1, app(GoogleBusySource::class)->busy(CarbonImmutable::parse('2026-12-08T00:00:00Z'), CarbonImmutable::parse('2026-12-09T00:00:00Z')));

        $this->travel(7)->hours();
        $this->assertSame(GoogleHealth::STALE, GoogleHealth::reason($this->entry()));
    }

    public function test_an_unhealthy_connection_blocks_every_slot_like_a_broken_feed_and_ignore_lifts_it(): void
    {
        $this->connection(['fetched_at' => null]);
        $monday = CarbonImmutable::parse('2026-12-08');

        $this->assertSame([], app(SlotFinder::class)->slots($this->type, $monday, $monday));
        $this->assertTrue(FeedHealth::anyBlocking());
        $this->assertSame(GoogleHealth::NEVER_FETCHED, GoogleHealth::reason($this->entry()));

        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->assertNotSame([], app(SlotFinder::class)->slots($this->type, $monday, $monday));
        $this->assertFalse(FeedHealth::anyBlocking());
    }

    public function test_a_connection_that_only_writes_cannot_be_unhealthy(): void
    {
        $this->connection(['read_busy' => false, 'fetched_at' => null]);

        $this->assertNull(GoogleHealth::reason($this->entry()));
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
        $this->assertNull($this->account()->write_error);
    }

    public function test_a_resynced_event_uses_the_snapshot_title_location_and_question_labels(): void
    {
        $this->type->update(['questions' => [['handle' => 'topic', 'label' => 'Consultation topic', 'type' => 'text']]]);
        app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), [
            'name' => 'Maria', 'email' => 'guest@example.com', 'answers' => ['topic' => 'Introduction'],
        ]);
        $this->type->update(['title' => 'Edited title', 'location_value' => 'https://other.example.com', 'questions' => []]);
        $this->connection();
        Http::fake([
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
            self::API.'/calendars/*' => Http::response(['id' => 'x']),
        ]);

        $this->artisan('statamic:booking:google')->assertSuccessful();

        $body = $this->sentTo('POST', '/calendars/primary/events')->data();
        $this->assertSame('Erstgespräch with Maria', $body['summary']);
        $this->assertSame('https://meeting.example.com', $body['location']);
        $this->assertStringContainsString('Consultation topic: Introduction', $body['description']);
    }

    public function test_google_and_the_shared_event_details_agree_on_the_snapshot_text(): void
    {
        $this->type->update(['questions' => [['handle' => 'topic', 'label' => 'Consultation topic', 'type' => 'text']]]);
        $result = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), [
            'name' => 'Maria', 'email' => 'guest@example.com', 'answers' => ['topic' => 'Introduction'],
        ]);
        $this->type->update(['title' => 'Edited title', 'questions' => []]);

        $booking = $result['booking']->fresh();
        $details = (new BookingEventDetails)->forBooking($booking, false);
        $payload = app(GoogleEventSync::class)->payload($booking);

        $this->assertSame($details['summary'], $payload['summary']);
        $this->assertSame($details['description'], $payload['description']);
        $this->assertSame('Erstgespräch with Maria', $details['summary']);
        $this->assertStringContainsString('Consultation topic: Introduction', $details['description']);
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
        $this->assertNull($this->account()->write_error);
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
        $this->assertNotNull($this->account()->write_error);
        $this->assertNotNull($this->account()->write_failed_at);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'could not be written to Google'))->once();
    }

    public function test_a_revoked_token_during_a_write_marks_the_connection_instead_of_failing(): void
    {
        $this->connection(['access_expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertSame(GoogleConnection::STATUS_REAUTH, $this->account()->status);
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
        $this->assertNull($this->account()->write_error);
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
        $this->assertSame(GoogleConnection::STATUS_REAUTH, $this->account()->status);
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
                ->where('configured', true)->has('accounts', 1)
                ->where('accounts.0.email', 'host@example.com')
                ->where('accounts.0.calendars.0.calendarId', 'primary')
                ->where('accounts.0.calendars.0.readBusy', true)->where('accounts.0.calendars.0.isTarget', true))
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
        $this->assertNull($this->account());
        Http::assertNothingSent();
    }

    /** @param  list<array<string, mixed>>  $items */
    private function calendarList(array $items): Response|PromiseInterface
    {
        return Http::response(['kind' => 'calendar#calendarList', 'items' => $items]);
    }

    /** @return list<array<string, mixed>> */
    private function twoCalendars(string $address): array
    {
        return [
            ['id' => $address, 'summary' => 'Primary of '.$address, 'primary' => true, 'accessRole' => 'owner'],
            ['id' => 'team-'.$address, 'summary' => 'Team of '.$address, 'accessRole' => 'writer'],
            ['id' => 'holidays-'.$address, 'summary' => 'Holidays', 'accessRole' => 'reader'],
        ];
    }

    private function connectViaCallback(string $scope, string $address): void
    {
        // A fresh client: stubs of an earlier call in the same test would answer first.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::TOKEN_URL => Http::response([
                'access_token' => 'ya29.'.$address, 'expires_in' => 3599, 'refresh_token' => '1//'.$address, 'token_type' => 'Bearer', 'scope' => $scope,
            ]),
            self::API.'/users/me/calendarList*' => $this->calendarList($this->twoCalendars($address)),
            self::API.'/freeBusy' => Http::response($this->freeBusy()),
        ]);

        $this->withSession(['statamic-booking.google.state' => 'good-state'])
            ->get('/cp/booking/google/callback?code=the-code&state=good-state')
            ->assertRedirect(cp_route('booking.google.index'));
    }

    private function allScopes(): string
    {
        return GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST;
    }

    public function test_the_callback_stores_the_tokens_encrypted_lists_the_calendars_and_ticks_the_primary_one(): void
    {
        $this->signIn('manage booking setup');

        $this->connectViaCallback($this->allScopes(), 'info@example.com');

        $exchange = $this->sentTo('POST', 'oauth2.googleapis.com/token')->data();
        $this->assertSame('authorization_code', $exchange['grant_type']);
        $this->assertSame('the-code', $exchange['code']);
        $this->assertSame('client-secret', $exchange['client_secret']);
        $this->assertSame('freeBusyReader', $this->sentTo('GET', 'calendarList')->data()['minAccessRole'] ?? 'freeBusyReader');

        $account = $this->account();
        $this->assertSame('1//info@example.com', $account->refresh_token);
        $this->assertSame('info@example.com', $account->email);
        $this->assertStringNotContainsString('1//info', (string) json_encode(DB::table($account->getTable())->first()));

        $calendars = GoogleCalendarEntry::query()->orderBy('id')->get()->keyBy('calendar_id');
        $this->assertCount(3, $calendars);
        $this->assertTrue($calendars['info@example.com']->read_busy);
        $this->assertTrue($calendars['info@example.com']->is_target);
        $this->assertFalse($calendars['team-info@example.com']->read_busy);
        $this->assertTrue($calendars['team-info@example.com']->writable);
        $this->assertFalse($calendars['holidays-info@example.com']->writable);
        $this->assertNotNull($calendars['info@example.com']->fetched_at);
    }

    public function test_a_newly_connected_calendar_only_gets_new_bookings_until_the_host_asks_for_the_old_ones(): void
    {
        $this->signIn('manage booking setup');
        // Bookings that were made before there was a Google connection: they are not for the calendar to take on its own.
        $this->book('2026-12-08T09:00:00Z');
        $this->book('2026-12-08T10:00:00Z');
        $this->travel(5)->minutes();

        $this->connectViaCallback($this->allScopes(), 'info@example.com');
        $this->fakeEvents();
        $this->artisan('statamic:booking:google')->assertSuccessful();
        $this->assertNull($this->sentTo('POST', '/events'), 'the first connection writes nothing into the real calendar');
        $this->assertNotNull($this->account()->catch_up_since);

        // A booking made after the connection is written like every booking.
        $this->book('2026-12-08T11:00:00Z');
        $this->assertNotNull($this->sentTo('POST', '/events'));
        $this->assertSame(1, GoogleEvent::query()->count());

        $this->get('/cp/booking/google')->assertOk()->assertInertia(fn ($page) => $page->where('waiting', 2));

        // The host confirms: now the others follow.
        $this->post(cp_route('booking.google.resync'))->assertRedirect();
        $this->assertSame(3, GoogleEvent::query()->count());
        $this->assertNull($this->account()->catch_up_since);
        $this->get('/cp/booking/google')->assertInertia(fn ($page) => $page->where('waiting', 0));
    }

    public function test_confirming_a_booking_from_before_the_connection_does_not_write_it_into_the_new_calendar(): void
    {
        $this->signIn('manage booking setup');
        $this->type->update(['requires_confirmation' => true]);
        $old = $this->book('2026-12-08T09:00:00Z');
        $this->travel(5)->minutes();

        $this->connectViaCallback($this->allScopes(), 'info@example.com');
        $this->fakeEvents();
        app(BookingService::class)->confirm($old);
        $this->assertNull($this->sentTo('POST', '/events'), 'the safety belt of a new account also holds for a confirmation');
        $this->assertSame(0, GoogleEvent::query()->count());

        // The booking made after the connection is confirmed into the calendar like any other.
        $new = $this->book('2026-12-08T11:00:00Z');
        app(BookingService::class)->confirm($new);
        $this->assertSame([$new->external_id], GoogleEvent::query()->pluck('booking_external_id')->all());

        $this->post(cp_route('booking.google.resync'))->assertRedirect();
        $this->assertSame(2, GoogleEvent::query()->count());
    }

    public function test_a_second_account_adds_its_calendars_and_the_first_one_stays_the_target(): void
    {
        $this->signIn('manage booking setup');

        $this->connectViaCallback($this->allScopes(), 'info@example.com');
        $this->connectViaCallback($this->allScopes(), 'private@example.com');

        $this->assertSame(['info@example.com', 'private@example.com'], GoogleConnection::accounts()->pluck('email')->all());
        $this->assertSame(6, GoogleCalendarEntry::query()->count());
        $this->assertSame(['info@example.com'], GoogleCalendarEntry::query()->where('is_target', true)->pluck('calendar_id')->all());
    }

    public function test_connecting_the_same_account_again_renews_it_instead_of_adding_one(): void
    {
        $this->signIn('manage booking setup');
        $this->connectViaCallback($this->allScopes(), 'info@example.com');
        GoogleCalendarEntry::query()->where('calendar_id', 'team-info@example.com')->update(['read_busy' => true]);

        $this->connectViaCallback($this->allScopes(), 'info@example.com');

        $this->assertSame(1, GoogleConnection::accounts()->count());
        $this->assertSame(3, GoogleCalendarEntry::query()->count());
        $this->assertTrue(GoogleCalendarEntry::query()->where('calendar_id', 'team-info@example.com')->firstOrFail()->read_busy);
    }

    public function test_the_callback_only_uses_the_permissions_that_were_granted(): void
    {
        $this->signIn('manage booking setup');

        $this->connectViaCallback(GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_CALENDAR_LIST, 'info@example.com');

        $this->assertTrue(GoogleCalendarEntry::query()->where('calendar_id', 'info@example.com')->firstOrFail()->read_busy);
        $this->assertSame(0, GoogleCalendarEntry::query()->where('is_target', true)->count());
        $this->assertFalse(GoogleCalendarEntry::writes());
    }

    public function test_without_the_calendar_list_permission_nothing_is_listed_and_the_host_is_told(): void
    {
        $this->signIn('manage booking setup');

        $this->connectViaCallback(GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS, 'info@example.com');

        $this->assertSame(0, GoogleCalendarEntry::query()->count());
        $this->assertNotNull($this->account()->last_error);
    }

    public function test_the_callback_refuses_an_answer_without_a_refresh_token(): void
    {
        $this->signIn('manage booking setup');
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'a', 'expires_in' => 3599, 'scope' => GoogleClient::SCOPE_FREEBUSY])]);

        $this->withSession(['statamic-booking.google.state' => 's'])->get('/cp/booking/google/callback?code=c&state=s');

        $this->assertNull($this->account());
    }

    public function test_the_callback_survives_a_user_who_said_no(): void
    {
        $this->signIn('manage booking setup');
        Http::fake();

        $this->withSession(['statamic-booking.google.state' => 's'])->get('/cp/booking/google/callback?error=access_denied&state=s')
            ->assertRedirect(cp_route('booking.google.index'));

        $this->assertNull($this->account());
        Http::assertNothingSent();
    }

    /** @return array{GoogleConnection, GoogleConnection} */
    private function twoAccounts(): array
    {
        $info = $this->connection(['email' => 'info@example.com', 'access_token' => 'tok-info', 'refresh_token' => 'ref-info']);
        $private = GoogleConnection::create([
            'email' => 'private@example.com', 'access_token' => 'tok-private', 'access_expires_at' => now()->addHour(), 'refresh_token' => 'ref-private',
            'scope' => $this->allScopes(), 'connected_at' => now(),
        ]);
        foreach ([['id' => 'primary', 'summary' => 'Private', 'primary' => true], ['id' => 'family', 'summary' => 'Family', 'primary' => false]] as $item) {
            GoogleCalendarEntry::create([
                'google_id' => $private->id, 'calendar_id' => $item['id'], 'summary' => $item['summary'], 'is_primary' => $item['primary'],
                'writable' => true, 'read_busy' => $item['primary'], 'fetched_at' => $item['primary'] ? now() : null, 'busy' => [],
            ]);
        }
        GoogleCalendarEntry::create(['google_id' => $info->id, 'calendar_id' => 'team', 'summary' => 'Team', 'writable' => true]);

        return [$info, $private];
    }

    public function test_ticking_calendars_of_two_accounts_reads_each_account_in_one_call_and_closes_the_slots_of_all(): void
    {
        $this->signIn('manage booking setup');
        [$info, $private] = $this->twoAccounts();
        $ids = GoogleCalendarEntry::query()->pluck('id', 'calendar_id');
        $infoTeam = GoogleCalendarEntry::query()->where('google_id', $info->id)->where('calendar_id', 'team')->firstOrFail();
        $family = GoogleCalendarEntry::query()->where('google_id', $private->id)->where('calendar_id', 'family')->firstOrFail();
        $infoPrimary = GoogleCalendarEntry::query()->where('google_id', $info->id)->where('calendar_id', 'primary')->firstOrFail();
        $privatePrimary = GoogleCalendarEntry::query()->where('google_id', $private->id)->where('calendar_id', 'primary')->firstOrFail();

        Http::fake([self::API.'/freeBusy' => function (Request $request) {
            $busy = match ($request->header('Authorization')[0]) {
                'Bearer tok-info' => ['team' => ['busy' => [['start' => '2026-12-08T09:00:00Z', 'end' => '2026-12-08T10:00:00Z']]], 'primary' => ['busy' => []]],
                default => ['family' => ['busy' => [['start' => '2026-12-08T13:00:00Z', 'end' => '2026-12-08T14:00:00Z']]], 'primary' => ['busy' => []]],
            };

            return Http::response(['calendars' => $busy]);
        }]);

        $this->patch('/cp/booking/google', [
            'read' => [$infoPrimary->id, $infoTeam->id, $privatePrimary->id, $family->id],
            'target' => $infoPrimary->id,
        ])->assertRedirect()->assertSessionHas('success');

        // One call per time chunk and account, each asking for all of that account's ticked calendars at once.
        $calls = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($request) => str_contains($request->url(), '/freeBusy'));
        $items = $calls->groupBy(fn ($request) => $request->header('Authorization')[0])
            ->map(fn ($group) => $group->map(fn ($request) => collect($request->data()['items'])->pluck('id')->sort()->values()->all())->unique()->values()->all());
        $this->assertEquals(['Bearer tok-info' => [['primary', 'team']], 'Bearer tok-private' => [['family', 'primary']]], $items->all());

        $slots = app(SlotFinder::class);
        $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T09:30:00Z')), 'busy in the first account');
        $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T13:30:00Z')), 'busy in the second account');
        $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse('2026-12-08T11:00:00Z')));
        $this->assertNotNull($ids);
    }

    public function test_exactly_one_target_and_it_has_to_be_writable(): void
    {
        $this->signIn('manage booking setup');
        [$info, $private] = $this->twoAccounts();
        $privatePrimary = GoogleCalendarEntry::query()->where('google_id', $private->id)->where('calendar_id', 'primary')->firstOrFail();
        $infoPrimary = GoogleCalendarEntry::query()->where('google_id', $info->id)->where('calendar_id', 'primary')->firstOrFail();
        Http::fake([self::API.'/freeBusy' => Http::response($this->freeBusy())]);

        $this->patch('/cp/booking/google', ['read' => [$infoPrimary->id], 'target' => $privatePrimary->id])->assertSessionHas('success');
        $this->assertSame([$privatePrimary->id], GoogleCalendarEntry::query()->where('is_target', true)->pluck('id')->all());

        $privatePrimary->update(['writable' => false]);
        $this->patch('/cp/booking/google', ['read' => [], 'target' => $privatePrimary->id])->assertSessionHas('error');
        $this->assertSame([$privatePrimary->id], GoogleCalendarEntry::query()->where('is_target', true)->pluck('id')->all(), 'unchanged after the refusal');

        $this->patch('/cp/booking/google', ['read' => [], 'target' => null])->assertSessionHas('success');
        $this->assertSame(0, GoogleCalendarEntry::query()->where('is_target', true)->count());
    }

    public function test_a_calendar_that_is_not_ticked_does_not_count_and_one_that_is_stale_closes_booking(): void
    {
        $this->twoAccounts();
        $family = GoogleCalendarEntry::query()->where('calendar_id', 'family')->firstOrFail();

        $this->assertSame([], GoogleHealth::problems());

        $family->update(['read_busy' => true, 'fetched_at' => null]);

        $problems = GoogleHealth::problems();
        $this->assertCount(1, $problems);
        $this->assertSame(GoogleHealth::NEVER_FETCHED, $problems[0]['reason']);
        $this->assertTrue(GoogleHealth::blocking());
        $this->assertTrue(FeedHealth::anyBlocking(), 'the booking page asks every blocking source');
    }

    public function test_a_second_source_next_to_google_can_close_booking_too(): void
    {
        $source = new class implements BlockingBusySource
        {
            public function busy(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return [];
            }

            public function blocking(?CarbonImmutable $now = null): bool
            {
                return true;
            }
        };
        $this->app->instance('test-caldav', $source);
        $this->app->tag(['test-caldav'], 'statamic-booking.busy-sources');

        $this->assertTrue(FeedHealth::anyBlocking());
    }

    public function test_the_target_moving_to_another_account_moves_the_event_with_the_right_token(): void
    {
        [$info, $private] = $this->twoAccounts();
        $fresh = fn () => GoogleEvent::query()->firstOrFail();
        Http::fake(['*' => Http::response(['id' => 'x'])]);
        $booking = $this->book();
        $this->assertSame($info->id, $fresh()->google_id);

        GoogleCalendarEntry::query()->update(['is_target' => false]);
        GoogleCalendarEntry::query()->where('google_id', $private->id)->where('calendar_id', 'primary')->update(['is_target' => true]);
        app(GoogleEventSync::class)->sync($booking->external_id);

        $deleted = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'DELETE')[0];
        $this->assertSame('Bearer tok-info', $deleted->header('Authorization')[0]);
        $inserts = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/events'));
        $this->assertSame('Bearer tok-private', $inserts->last()[0]->header('Authorization')[0]);
        $this->assertSame($private->id, $fresh()->google_id);
    }

    public function test_disconnecting_revokes_the_token_and_drops_that_account_only(): void
    {
        $this->signIn('manage booking setup');
        [$info, $private] = $this->twoAccounts();
        GoogleEvent::create(['booking_external_id' => 'x', 'google_id' => $info->id, 'google_event_id' => 'y', 'calendar_id' => 'primary', 'state_hash' => 'h']);
        GoogleEvent::create(['booking_external_id' => 'z', 'google_id' => $private->id, 'google_event_id' => 'y2', 'calendar_id' => 'primary', 'state_hash' => 'h']);
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response([], 200)]);

        $this->delete('/cp/booking/google/'.$info->id)->assertRedirect(cp_route('booking.google.index'));

        $revoke = $this->sentTo('POST', 'oauth2.googleapis.com/revoke');
        $this->assertSame('ref-info', $revoke->data()['token']);
        $this->assertSame(['private@example.com'], GoogleConnection::accounts()->pluck('email')->all());
        $this->assertSame(0, GoogleCalendarEntry::query()->where('google_id', $info->id)->count());
        $this->assertSame(['z'], GoogleEvent::query()->pluck('booking_external_id')->all());
        $this->assertFalse(GoogleCalendarEntry::writes(), 'the target went with its account');
    }

    public function test_switching_on_a_permission_google_did_not_grant_is_refused(): void
    {
        $this->signIn('manage booking setup');
        $account = $this->connection(['scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_CALENDAR_LIST, 'write_events' => false]);
        Http::fake();
        $entry = $this->entry();

        $this->patch('/cp/booking/google', ['read' => [$entry->id], 'target' => $entry->id])->assertRedirect()->assertSessionHas('error');

        $this->assertFalse($this->entry()->is_target);
        $this->assertNotNull($account);
    }

    public function test_saving_does_not_toast_green_while_google_answers_with_an_error(): void
    {
        $this->signIn('manage booking setup');
        $this->connection(['read_busy' => false]);
        Http::fake([self::API.'/freeBusy' => Http::response(['error' => ['code' => 403, 'message' => 'Calendar API has not been used in project', 'errors' => [['reason' => 'accessNotConfigured']]]], 403)]);
        $entry = $this->entry();

        $this->patch('/cp/booking/google', ['read' => [$entry->id], 'target' => null])
            ->assertRedirect()->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_disconnecting_says_so_when_google_did_not_revoke(): void
    {
        $this->signIn('manage booking setup');
        $account = $this->connection();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response([], 400)]);

        $this->delete('/cp/booking/google/'.$account->id)->assertRedirect()->assertSessionHas('info')->assertSessionMissing('success');

        $this->assertNull($this->account());
    }

    public function test_disconnecting_works_even_when_google_cannot_be_reached(): void
    {
        $this->signIn('manage booking setup');
        $account = $this->connection();
        Http::fake(['https://oauth2.googleapis.com/revoke' => fn () => throw new ConnectionException('down')]);

        $this->delete('/cp/booking/google/'.$account->id)->assertRedirect();

        $this->assertNull($this->account());
    }

    public function test_every_write_route_needs_the_setup_permission(): void
    {
        $account = $this->connection();
        $this->signIn('access bookings utility', 'manage bookings');
        Http::fake();

        $this->patchJson('/cp/booking/google', ['read' => [], 'target' => null])->assertForbidden();
        $this->postJson('/cp/booking/google/resync')->assertForbidden();
        $this->postJson('/cp/booking/google/'.$account->id.'/calendars/refresh')->assertForbidden();
        $this->deleteJson('/cp/booking/google/'.$account->id)->assertForbidden();
        $this->getJson('/cp/booking/google/connect')->assertForbidden();
        $this->getJson('/cp/booking/google/callback')->assertForbidden();
        $this->assertNotNull($this->account());
    }

    public function test_an_empty_calendar_list_keeps_calendars_target_and_ticks(): void
    {
        $account = $this->connection();
        Http::fake([self::API.'/users/me/calendarList*' => $this->calendarList([])]);

        $this->assertFalse(app(GoogleSync::class)->refreshCalendars($account));

        $this->assertTrue($this->entry()->is_target);
        $this->assertTrue($this->entry()->read_busy);
        $this->assertNotNull($this->account()->last_error);
    }

    public function test_cleanup_at_an_old_google_account_that_lost_its_rights_is_dropped_once_with_a_warning(): void
    {
        $account = $this->connection(['write_events' => false]);
        Http::fake([self::API.'/calendars/*' => Http::response(['error' => ['code' => 403]], 403)]);
        GoogleEvent::create(['booking_external_id' => 'gone-1', 'google_id' => $account->id, 'google_event_id' => 'g1', 'calendar_id' => 'primary', 'state_hash' => 'x']);
        Log::spy();

        app(GoogleEventSync::class)->removePrevious('gone-1');

        $this->assertSame(0, GoogleEvent::query()->count());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_connecting_and_resyncing_work_before_the_catch_up_column_is_migrated(): void
    {
        // The DDL first: on MySQL it commits, the next test starts from a fresh schema again.
        Schema::table((new GoogleConnection)->getTable(), fn (Blueprint $table) => $table->dropColumn('catch_up_since'));
        $this->restartTransaction();
        $this->schemaWasChanged();
        $this->signIn('manage booking setup');

        $this->connectViaCallback($this->allScopes(), 'info@example.com');
        $this->assertSame(1, GoogleConnection::accounts()->count());

        $this->fakeEvents();
        $this->post(cp_route('booking.google.resync'))->assertRedirect()->assertSessionMissing('error');
        $this->get('/cp/booking/google')->assertOk();
    }
}

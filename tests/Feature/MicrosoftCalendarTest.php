<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Contracts\RefreshesBusySource;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftAlert;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftEventSync;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftHealth;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftSync;
use Goldnead\StatamicBooking\Native\Microsoft\SyncMicrosoftEvent;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class MicrosoftCalendarTest extends TestCase
{
    private const API = 'https://graph.microsoft.com/v1.0';

    private const TOKEN = 'https://login.microsoftonline.com/common/oauth2/v2.0/token';

    private const CALENDAR = '/me/calendars/primary';

    private const STATE = 'statamic-booking.microsoft.state';

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config([
            'statamic-booking.native.host_email' => 'host@example.com',
            'statamic-booking.native.microsoft.client_id' => 'client-id',
            'statamic-booking.native.microsoft.client_secret' => 'client-secret',
        ]);
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung', 'title' => 'Erstgespräch', 'duration_minutes' => 30,
            'min_notice_minutes' => 60, 'slot_interval_minutes' => 15, 'location_value' => 'https://meet.example.com',
        ]);
        Http::preventStrayRequests();
    }

    private function signIn(string ...$permissions): void
    {
        config(['statamic.editions.pro' => true]);
        $role = Role::make('microsoft-test-'.uniqid())->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    private function microsoft(array $settings = [], array $credentials = []): MicrosoftCalendarEntry
    {
        $account = MicrosoftConnection::create($credentials + [
            'graph_user_id' => 'identity-1', 'email' => 'host@outlook.com', 'scope' => MicrosoftClient::SCOPES,
            'access_token' => 'access-token-1', 'refresh_token' => 'refresh-token-1',
            'access_expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);

        return MicrosoftCalendarEntry::create($settings + [
            'microsoft_id' => $account->id, 'calendar_id' => 'primary', 'summary' => 'Outlook Calendar', 'is_primary' => true,
            'writable' => true, 'read_busy' => true, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ])->load('account');
    }

    private function google(bool $isTarget = true): GoogleCalendarEntry
    {
        $account = GoogleConnection::create([
            'email' => 'host@gmail.com', 'access_token' => 'google-access', 'refresh_token' => 'google-refresh',
            'access_expires_at' => now()->addHour(),
            'scope' => GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_CALENDAR_LIST,
        ]);

        return GoogleCalendarEntry::create([
            'google_id' => $account->id, 'calendar_id' => 'google-primary', 'summary' => 'Google Calendar',
            'writable' => true, 'is_target' => $isTarget,
        ]);
    }

    private function book(string $at = '2026-12-08T10:00:00Z'): Booking
    {
        return app(BookingService::class)->book($this->type, CarbonImmutable::parse($at), [
            'name' => 'Maria', 'email' => 'guest@example.com', 'timezone' => 'Europe/Berlin',
        ])['booking'];
    }

    private function requests(string $method, string $contains): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === $method && str_contains($request->url(), $contains))
            ->pluck(0)->all();
    }

    private function calendarList(): array
    {
        return [
            ['id' => 'primary', 'name' => 'Outlook Calendar', 'isDefaultCalendar' => true, 'canEdit' => true],
            ['id' => 'work', 'name' => 'Work', 'isDefaultCalendar' => false, 'canEdit' => true],
            ['id' => 'holidays', 'name' => 'Holidays', 'isDefaultCalendar' => false, 'canEdit' => false],
        ];
    }

    private function event(string $status, string $from, string $to, array $properties = []): array
    {
        return $properties + [
            'id' => $from.'-'.$status,
            'showAs' => $status,
            'isCancelled' => false,
            'start' => ['dateTime' => $from, 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $to, 'timeZone' => 'UTC'],
        ];
    }

    public function test_oauth_verifies_state_before_contacting_microsoft_and_consumes_it(): void
    {
        $this->signIn('manage booking setup');
        Http::fake();

        $response = $this->get('/cp/booking/microsoft/connect')
            ->assertRedirectContains('https://login.microsoftonline.com/common/oauth2/v2.0/authorize?');
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame(MicrosoftClient::SCOPES, $params['scope']);
        $this->assertSame(cp_route('booking.microsoft.callback'), $params['redirect_uri']);
        $this->assertSame('select_account', $params['prompt']);
        $this->assertSame(session(self::STATE), $params['state']);
        $this->assertSame(40, strlen($params['state']));

        $this->get('/cp/booking/microsoft/callback?code=code&state=wrong')
            ->assertRedirect(cp_route('booking.microsoft.index'))->assertSessionHas('error')->assertSessionMissing(self::STATE);
        $this->withSession([self::STATE => 'expected'])
            ->get('/cp/booking/microsoft/callback?state=expected&error=access_denied')->assertSessionHas('error');

        $this->assertSame(0, MicrosoftConnection::query()->count());
        Http::assertNothingSent();
    }

    public function test_oauth_connects_multiple_accounts_and_reconnects_by_graph_identity(): void
    {
        $this->signIn('manage booking setup');
        $google = $this->google();
        Http::fake([
            self::TOKEN => Http::sequence()
                ->push(['access_token' => 'personal', 'refresh_token' => 'refresh-1', 'scope' => MicrosoftClient::SCOPES])
                ->push(['access_token' => 'work', 'refresh_token' => 'refresh-2', 'scope' => MicrosoftClient::SCOPES])
                ->push(['access_token' => 'renewed', 'refresh_token' => 'refresh-3', 'scope' => MicrosoftClient::SCOPES]),
            self::API.'/me?*' => Http::sequence()
                ->push(['id' => 'identity-1', 'mail' => 'personal@outlook.com'])
                ->push(['id' => 'identity-2', 'mail' => null, 'userPrincipalName' => 'work@example.com'])
                ->push(['id' => 'identity-1', 'mail' => 'changed@outlook.com']),
            self::API.'/me/calendars?*' => Http::response(['value' => $this->calendarList()]),
            self::API.'/me/calendars/*/calendarView*' => Http::response(['value' => []]),
        ]);

        foreach (['personal', 'work', 'renewed'] as $code) {
            $this->withSession([self::STATE => 'expected'])->get('/cp/booking/microsoft/callback?code='.$code.'&state=expected')
                ->assertRedirect(cp_route('booking.microsoft.index'))->assertSessionHas('success');
        }

        $accounts = MicrosoftConnection::accounts();
        $this->assertSame(['changed@outlook.com', 'work@example.com'], $accounts->pluck('email')->all());
        $raw = DB::table($accounts[0]->getTable())->where('id', $accounts[0]->id)->first();
        $this->assertNotSame('renewed', $raw->access_token);
        $this->assertNotSame('refresh-3', $raw->refresh_token);
        $this->assertSame('refresh-3', $accounts[0]->refresh_token);
        $this->assertArrayNotHasKey('access_token', $accounts[0]->toArray());
        $this->assertArrayNotHasKey('refresh_token', $accounts[0]->toArray());
        // A new account must not take over the bookings from before it on its own: the host confirms that.
        $this->assertNotNull($accounts[0]->catch_up_since);
        $this->assertNotNull($accounts[1]->catch_up_since);
        $this->assertSame('authorization_code', $this->requests('POST', '/token')[0]['grant_type']);
        $this->assertSame(['primary', 'primary'], MicrosoftCalendarEntry::reading()->pluck('calendar_id')->all());
        $this->assertNull(MicrosoftCalendarEntry::selected());
        $this->assertSame($google->id, TargetCalendar::current()['id']);

        $this->get('/cp/booking/microsoft')->assertOk()
            ->assertInertia(fn ($page) => $page->component('statamic-booking::Microsoft/Index')
                ->where('configured', true)->has('accounts', 2)
                ->where('accounts.0.email', 'changed@outlook.com')
                ->where('currentTarget.provider', 'google')->where('currentTarget.account', 'host@gmail.com'))
            ->assertDontSee('refresh-3');
    }

    public function test_first_writable_primary_is_selected_and_list_reload_keeps_ticks(): void
    {
        $this->signIn('manage booking setup');
        $next = self::API.'/me/calendars?$skiptoken=second';
        $lists = 0;
        Http::fake([
            self::TOKEN => Http::response([
                'access_token' => 'personal', 'refresh_token' => 'refresh', 'scope' => MicrosoftClient::SCOPES,
            ]),
            self::API.'/me?*' => Http::response(['id' => 'identity-1', 'mail' => 'personal@outlook.com']),
            self::API.'/me/calendars?*' => function (Request $request) use ($next, &$lists) {
                if ($request->url() === $next) {
                    return Http::response(['value' => array_slice($this->calendarList(), 1)]);
                }

                return ++$lists === 1
                    ? Http::response(['value' => [$this->calendarList()[0]], '@odata.nextLink' => $next])
                    : Http::response(['value' => array_slice($this->calendarList(), 0, 2)]);
            },
            self::API.'/me/calendars/*/calendarView*' => Http::response(['value' => []]),
        ]);

        $this->withSession([self::STATE => 'expected', '_token' => 'csrf-test'])->get('/cp/booking/microsoft/callback?code=personal&state=expected')
            ->assertSessionHas('success');

        $this->assertSame('microsoft', TargetCalendar::current()['provider']);
        $this->assertSame('primary', MicrosoftCalendarEntry::target()->calendar_id);
        $entries = MicrosoftCalendarEntry::query()->get()->keyBy('calendar_id');
        $this->assertCount(3, $entries);
        $this->assertFalse($entries['holidays']->writable);
        $this->assertFalse($entries['work']->read_busy);

        $this->patch('/cp/booking/microsoft', ['_token' => 'csrf-test', 'read' => [$entries['work']->id], 'target' => $entries['primary']->id])
            ->assertSessionHas('success');
        $this->post('/cp/booking/microsoft/'.$entries['primary']->microsoft_id.'/calendars/refresh', ['_token' => 'csrf-test'])
            ->assertSessionHas('success');

        $this->assertSame(['work'], MicrosoftCalendarEntry::reading()->pluck('calendar_id')->all());
        $this->assertSame('primary', MicrosoftCalendarEntry::target()->calendar_id);
        $this->assertSame(2, MicrosoftCalendarEntry::query()->count());
        $this->assertNotNull($entries['work']->fresh()->fetched_at);
    }

    public function test_failed_code_exchange_and_missing_refresh_token_leave_no_account(): void
    {
        $this->signIn('manage booking setup');
        Http::fake([
            self::TOKEN => Http::sequence()->push(['error' => 'invalid_client'], 400)->push(['access_token' => 'short-lived']),
        ]);

        foreach (['invalid', 'missing-refresh'] as $code) {
            $this->withSession([self::STATE => 'expected'])->get('/cp/booking/microsoft/callback?code='.$code.'&state=expected')
                ->assertRedirect(cp_route('booking.microsoft.index'))->assertSessionHas('error');
        }

        $this->assertSame(0, MicrosoftConnection::query()->count());
        Http::assertSentCount(2);
    }

    public function test_a_401_refreshes_and_retries_once_and_stores_the_rotated_token(): void
    {
        $entry = $this->microsoft();
        Http::fake([
            self::API.self::CALENDAR.'/calendarView*' => Http::sequence()->push([], 401)->push(['value' => []]),
            self::TOKEN => Http::response(['access_token' => 'renewed', 'refresh_token' => 'rotated', 'scope' => 'https://graph.microsoft.com/Calendars.ReadWrite']),
        ]);

        $this->assertTrue(app(MicrosoftSync::class)->refresh($entry->account));

        $view = $this->requests('GET', '/calendarView');
        $this->assertSame('Bearer access-token-1', $view[0]->header('Authorization')[0]);
        $this->assertSame('Bearer renewed', $view[1]->header('Authorization')[0]);
        $this->assertSame('refresh-token-1', $this->requests('POST', '/token')[0]['refresh_token']);
        $account = $entry->account->fresh();
        $this->assertSame('rotated', $account->refresh_token);
        $this->assertTrue($account->canRead());
        $this->assertTrue($account->canWrite());
        Http::assertSentCount(3);
    }

    public function test_invalid_grant_requires_reconnection_and_stops_retrying(): void
    {
        $entry = $this->microsoft(credentials: ['access_expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertFalse(app(MicrosoftSync::class)->refresh($entry->account));
        $this->assertSame(MicrosoftConnection::STATUS_REAUTH, $entry->account->fresh()->status);
        $this->assertNull($entry->account->fresh()->access_token);
        $this->assertSame(MicrosoftHealth::REAUTH, MicrosoftHealth::reason($entry->fresh()));
        $this->assertFalse(app(MicrosoftSync::class)->refresh($entry->account));
        Http::assertSentCount(1);
    }

    public function test_calendar_view_follows_pages_and_only_blocks_busy_events(): void
    {
        $entry = $this->microsoft(['fetched_at' => null]);
        $next = self::API.self::CALENDAR.'/calendarView?$skiptoken=next%2Bpage';
        Http::fake(function (Request $request) use ($next) {
            if ($request->url() === $next) {
                return Http::response(['value' => [
                    $this->event('oof', '2026-12-08T12:00:00', '2026-12-08T13:00:00'),
                    $this->event('tentative', '2026-12-08T14:00:00', '2026-12-08T15:00:00'),
                    $this->event('busy', '2026-12-08T23:00:00', '2026-12-09T23:00:00', ['isAllDay' => true]),
                ]]);
            }

            return Http::response([
                '@odata.nextLink' => $next,
                'value' => [
                    $this->event('busy', '2026-12-08T09:00:00.0000000', '2026-12-08T10:00:00.0000000'),
                    $this->event('free', '2026-12-08T10:00:00', '2026-12-08T10:30:00'),
                    $this->event('busy', '2026-12-08T11:00:00', '2026-12-08T11:30:00', ['isCancelled' => true]),
                    $this->event('workingElsewhere', '2026-12-08T13:00:00', '2026-12-08T13:30:00'),
                ],
            ]);
        });

        $this->assertTrue(app(MicrosoftSync::class)->refresh($entry->account));
        Http::assertSentCount(2);
        foreach ($this->requests('GET', '/calendarView') as $request) {
            $this->assertStringContainsString('outlook.timezone="UTC"', $request->header('Prefer')[0]);
            $this->assertSame('Bearer access-token-1', $request->header('Authorization')[0]);
        }
        $this->assertSame($next, $this->requests('GET', '/calendarView')[1]->url());
        $slots = app(SlotFinder::class);
        foreach (['2026-12-08T09:30:00Z', '2026-12-08T12:30:00Z', '2026-12-08T14:30:00Z', '2026-12-09T09:30:00Z'] as $at) {
            $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse($at)));
        }
        foreach (['2026-12-08T10:00:00Z', '2026-12-08T11:00:00Z', '2026-12-08T13:00:00Z'] as $at) {
            $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse($at)));
        }
    }

    public function test_an_invalid_pagination_link_does_not_send_a_bearer_token_or_replace_the_cache(): void
    {
        $busy = [['2026-12-08T10:00:00Z', '2026-12-08T11:00:00Z']];
        $entry = $this->microsoft(['busy' => $busy]);
        Http::fake([
            self::API.self::CALENDAR.'/calendarView*' => Http::response(['value' => [], '@odata.nextLink' => 'https://other.example.com/next']),
        ]);

        $this->assertFalse(app(MicrosoftSync::class)->refresh($entry->account));
        $this->assertSame($busy, $entry->fresh()->busy);
        $this->assertNotNull($entry->fresh()->last_error);
        Http::assertSentCount(1);
    }

    public function test_slots_apply_health_policy_and_the_host_is_alerted_once_per_outage(): void
    {
        Mail::fake();
        $entry = $this->microsoft(['fetched_at' => null]);
        $date = CarbonImmutable::parse('2026-12-08');
        $slots = app(SlotFinder::class);

        $this->assertSame([], $slots->slots($this->type, $date, $date));
        $this->assertTrue(FeedHealth::anyBlocking());
        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->assertNotSame([], $slots->slots($this->type, $date, $date));
        $this->assertFalse(FeedHealth::anyBlocking());
        $alert = app(MicrosoftAlert::class);
        $alert->check();
        Mail::assertNothingQueued();

        config(['statamic-booking.native.feeds.when_unhealthy' => 'block']);
        $alert->check();
        $alert->check();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->label === 'Microsoft 365 / Outlook' && $mail->hasTo('host@example.com'));

        $entry->update(['fetched_at' => now()]);
        $alert->check();
        $entry->update(['fetched_at' => null]);
        $alert->check();
        Mail::assertQueuedCount(2);
    }

    public function test_booking_refreshes_stale_microsoft_data_before_reserving_the_slot(): void
    {
        $this->microsoft(['fetched_at' => now()->subMinutes(2)]);
        Http::fake([
            self::API.self::CALENDAR.'/calendarView*' => Http::response(['value' => [$this->event('busy', '2026-12-08T10:00:00', '2026-12-08T10:30:00')]]),
        ]);

        $this->expectException(SlotTakenException::class);
        $this->book();
    }

    public function test_writes_follow_commit_confirmation_rescheduling_and_cancellation(): void
    {
        $this->microsoft();
        $this->type->update(['requires_confirmation' => true]);
        config(['statamic-booking.native.microsoft.mark_busy' => true]);
        Http::fake([
            self::API.self::CALENDAR.'/events' => Http::sequence()->push(['id' => 'old/id'], 201)->push(['id' => 'new/id'], 201),
            self::API.'/me/events/*' => fn (Request $request) => Http::response(null, $request->method() === 'DELETE' ? 204 : 200),
        ]);

        DB::beginTransaction();
        $old = $this->book();
        Http::assertNothingSent();
        DB::commit();

        $create = $this->requests('POST', '/events')[0]->data();
        $this->assertSame('(request) Erstgespräch with Maria', $create['subject']);
        $this->assertSame('tentative', $create['showAs']);
        $this->assertSame(['dateTime' => '2026-12-08T10:00:00', 'timeZone' => 'UTC'], $create['start']);
        $this->assertSame('2026-12-08T10:30:00', $create['end']['dateTime']);
        $this->assertSame('text', $create['body']['contentType']);
        $this->assertSame('https://meet.example.com', $create['location']['displayName']);
        $this->assertFalse($create['isReminderOn']);
        $this->assertArrayNotHasKey('attendees', $create);

        $service = app(BookingService::class);
        $service->confirm($old);
        $patch = $this->requests('PATCH', '/me/events/old%2Fid')[0]->data();
        $this->assertSame('busy', $patch['showAs']);
        $this->assertArrayNotHasKey('transactionId', $patch);

        $new = $service->reschedule($old->fresh(), CarbonImmutable::parse('2026-12-09T10:00:00Z'))['booking'];
        $this->assertCount(1, $this->requests('DELETE', '/me/events/old%2Fid'));
        $this->assertSame([$new->external_id], MicrosoftEvent::query()->pluck('booking_external_id')->all());

        $service->confirm($new);
        $service->cancelByHost($new->fresh());
        $this->assertCount(1, $this->requests('DELETE', '/me/events/new%2Fid'));
        $this->assertSame(0, MicrosoftEvent::query()->count());
    }

    public function test_a_failed_create_keeps_the_booking_and_catch_up_reuses_the_transaction_id(): void
    {
        $entry = $this->microsoft(['read_busy' => false]);
        Http::fake([
            self::API.self::CALENDAR.'/events' => Http::sequence()
                ->push(['error' => ['message' => 'sensitive body']], 503, ['Retry-After' => '120'])->push(['id' => 'saved-event'], 201),
            self::API.'/me/calendars?*' => Http::response(['value' => $this->calendarList()]),
        ]);

        $booking = $this->book();
        $pending = MicrosoftEvent::query()->firstOrFail();
        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertNull($pending->microsoft_event_id);
        $this->assertStringContainsString('503', $entry->account->fresh()->write_error);
        $this->assertStringNotContainsString('sensitive body', $entry->account->fresh()->write_error);
        $this->assertArrayNotHasKey('pending_payload', $pending->toArray());

        $this->assertSame(0, Artisan::call('statamic:booking:microsoft'));
        $this->assertSame(0, Artisan::call('statamic:booking:microsoft'));
        $creates = $this->requests('POST', '/events');
        $this->assertCount(2, $creates);
        $this->assertSame('free', $creates[0]['showAs']);
        $this->assertSame($pending->transaction_id, $creates[0]['transactionId']);
        $this->assertSame($creates[0]->data(), $creates[1]->data());
        $this->assertSame('saved-event', $pending->fresh()->microsoft_event_id);
        $this->assertNull($pending->fresh()->pending_payload);
        $this->assertNull($entry->account->fresh()->write_error);
    }

    public function test_a_real_queue_honors_retry_after(): void
    {
        $this->microsoft(['read_busy' => false, 'is_target' => false]);
        $booking = $this->book();
        MicrosoftCalendarEntry::query()->update(['is_target' => true]);
        Http::fake([self::API.self::CALENDAR.'/events' => Http::response(null, 429, ['Retry-After' => '95'])]);

        $driverJob = $this->createMock(Job::class);
        $driverJob->method('attempts')->willReturn(1);
        $driverJob->expects($this->once())->method('release')->with(95);
        $job = (new SyncMicrosoftEvent($booking->external_id))->setJob($driverJob);
        $job->handle(app(MicrosoftEventSync::class));

        Http::assertSentCount(1);
    }

    public function test_a_reschedule_can_overlap_the_old_booking_even_if_outlook_marks_it_busy(): void
    {
        $this->microsoft();
        Http::fake([
            self::API.self::CALENDAR.'/events' => Http::sequence()->push(['id' => 'old'], 201)->push(['id' => 'new'], 201),
            self::API.'/me/events/old' => Http::response(null, 204),
            self::API.self::CALENDAR.'/calendarView*' => Http::response(['value' => [
                $this->event('busy', '2026-12-08T10:00:00', '2026-12-08T10:30:00', ['id' => 'old']),
            ]]),
        ]);

        $old = $this->book();
        $this->travel(2)->minutes();
        $new = app(BookingService::class)->reschedule($old, CarbonImmutable::parse('2026-12-08T10:15:00Z'))['booking'];

        $this->assertSame([$new->external_id], MicrosoftEvent::query()->pluck('booking_external_id')->all());
        $this->assertCount(1, $this->requests('GET', '/calendarView'));
    }

    public function test_catch_up_retries_failed_cross_provider_cleanup_without_recreating_the_new_event(): void
    {
        $google = $this->google();
        $microsoft = $this->microsoft(['is_target' => false, 'read_busy' => false]);
        $this->signIn('manage booking setup');
        Http::fake([
            GoogleClient::API.'/calendars/*' => Http::sequence()->push(['id' => 'google-event'])->push([], 503)->push(null, 204),
            self::API.self::CALENDAR.'/events' => Http::response(['id' => 'outlook-event'], 201),
            self::API.'/me/calendars?*' => Http::response(['value' => $this->calendarList()]),
        ]);

        $this->book();
        $this->patch('/cp/booking/microsoft', ['read' => [], 'target' => $microsoft->id])->assertSessionHas('success');
        $this->assertFalse($google->fresh()->is_target);
        $this->assertSame(1, GoogleEvent::query()->count());
        $this->assertSame(1, MicrosoftEvent::query()->count());

        $this->assertSame(0, Artisan::call('statamic:booking:microsoft'));
        $this->assertSame(0, GoogleEvent::query()->count());
        $this->assertCount(1, $this->requests('POST', '/me/calendars/primary/events'));
        $this->assertCount(2, $this->requests('DELETE', '/calendars/google-primary/events'));
    }

    public function test_every_host_picks_its_own_target_on_the_page_and_clearing_one_leaves_the_other(): void
    {
        $this->signIn('manage booking setup');
        $second = Host::create(['name' => 'Ben', 'active' => true]);
        $entries = [];
        foreach ([Host::default(), $second] as $host) {
            $account = (new MicrosoftConnection)->forceFill([
                'host_id' => $host->id, 'graph_user_id' => 'id-'.$host->id, 'email' => 'h'.$host->id.'@outlook.test', 'access_token' => 'x', 'refresh_token' => 'y',
                'access_expires_at' => now()->addHour(), 'scope' => MicrosoftClient::SCOPES, 'status' => 'connected', 'connected_at' => now(),
            ]);
            $account->save();
            $entries[$host->id] = MicrosoftCalendarEntry::create([
                'microsoft_id' => $account->id, 'calendar_id' => 'cal-'.$host->id, 'summary' => 'Calendar '.$host->id, 'writable' => true,
                'read_busy' => false, 'is_target' => false, 'fetched_at' => now(), 'busy' => [],
            ]);
        }
        $first = Host::default();

        // The page sends one choice per host: both get their target, neither takes the other's away.
        $this->patch('/cp/booking/microsoft', ['read' => [], 'targets' => [$first->id => $entries[$first->id]->id, $second->id => $entries[$second->id]->id]])->assertSessionHas('success');
        $this->assertTrue($entries[$first->id]->fresh()->is_target);
        $this->assertTrue($entries[$second->id]->fresh()->is_target);
        $this->get('/cp/booking/microsoft')->assertOk()->assertInertia(fn ($page) => $page
            ->where('hostTargets.0.target.account', 'h'.$first->id.'@outlook.test')
            ->where('hostTargets.1.target.account', 'h'.$second->id.'@outlook.test'));

        // A key that is no host, or a calendar of another host's account, is refused instead of clearing or setting the wrong target.
        $this->patch('/cp/booking/microsoft', ['read' => [], 'targets' => [999 => null]])->assertSessionHasErrors('targets');
        $this->patch('/cp/booking/microsoft', ['read' => [], 'targets' => [$first->id => $entries[$second->id]->id]])->assertSessionHasErrors('targets');
        $this->assertTrue($entries[$first->id]->fresh()->is_target);
        $this->assertTrue($entries[$second->id]->fresh()->is_target);

        // "None" for one host clears that host's target only.
        $this->patch('/cp/booking/microsoft', ['read' => [], 'targets' => [$first->id => $entries[$first->id]->id, $second->id => null]])->assertSessionHas('success');
        $this->assertTrue($entries[$first->id]->fresh()->is_target);
        $this->assertFalse($entries[$second->id]->fresh()->is_target);
    }

    public function test_moving_the_target_both_ways_writes_then_cleans_up_with_the_old_account(): void
    {
        $google = $this->google();
        $microsoft = $this->microsoft(['is_target' => false, 'read_busy' => false]);
        $this->signIn('manage booking setup');
        Http::fake([
            GoogleClient::API.'/calendars/*' => Http::response(['id' => 'google-event']),
            self::API.self::CALENDAR.'/events' => Http::response(['id' => 'outlook-event'], 201),
            self::API.'/me/events/outlook-event' => Http::response(null, 204),
            self::API.self::CALENDAR.'/calendarView*' => Http::response(['value' => []]),
        ]);

        $booking = $this->book();
        $this->assertSame(1, GoogleEvent::query()->count());
        $this->patch('/cp/booking/microsoft', ['read' => [$microsoft->id], 'target' => $microsoft->id])->assertSessionHas('success');
        $this->assertFalse($google->fresh()->is_target);
        $this->assertSame('microsoft', TargetCalendar::current()['provider']);
        $this->assertSame($booking->external_id, MicrosoftEvent::query()->firstOrFail()->booking_external_id);
        $this->assertSame(0, GoogleEvent::query()->count());
        $this->get('/cp/booking/google')->assertOk()
            ->assertInertia(fn ($page) => $page->where('currentTarget.provider', 'microsoft')->where('currentTarget.calendar', 'Outlook Calendar'));

        $this->patch('/cp/booking/google', ['read' => [], 'target' => null])->assertSessionHas('success');
        $this->assertTrue($microsoft->fresh()->is_target);
        $this->patch('/cp/booking/google', ['read' => [], 'target' => $google->id])->assertSessionHas('success');
        $this->assertFalse($microsoft->fresh()->is_target);
        $this->assertSame('google', TargetCalendar::current()['provider']);
        $this->assertSame($booking->external_id, GoogleEvent::query()->firstOrFail()->booking_external_id);
        $this->assertSame(0, MicrosoftEvent::query()->count());
        $calls = Http::recorded()->pluck(0)->filter(fn (Request $request) => str_contains($request->url(), '/events'))->values();
        $this->assertSame(['POST', 'POST', 'DELETE', 'POST', 'DELETE'], $calls->map(fn (Request $request) => $request->method())->all());
        $this->assertSame('Bearer google-access', $calls[2]->header('Authorization')[0]);
        $this->assertSame('Bearer access-token-1', $calls[4]->header('Authorization')[0]);
    }

    public function test_read_only_target_is_rejected_and_disconnect_keeps_events_at_microsoft(): void
    {
        $entry = $this->microsoft();
        $this->signIn('manage booking setup');
        Http::fake([self::API.self::CALENDAR.'/events' => Http::response(['id' => 'outlook-event'], 201)]);
        $this->book();
        $readOnly = MicrosoftCalendarEntry::create([
            'microsoft_id' => $entry->microsoft_id, 'calendar_id' => 'read-only', 'writable' => false,
        ]);

        $this->patch('/cp/booking/microsoft', ['read' => [], 'target' => $readOnly->id])->assertSessionHas('error');
        $this->assertTrue($entry->fresh()->is_target);
        $this->delete('/cp/booking/microsoft/'.$entry->microsoft_id)->assertRedirect(cp_route('booking.microsoft.index'));
        $this->assertSame(0, MicrosoftConnection::query()->count());
        $this->assertSame(0, MicrosoftCalendarEntry::query()->count());
        $this->assertSame(0, MicrosoftEvent::query()->count());
        Http::assertSentCount(1);
    }

    public function test_control_panel_actions_require_setup_permission_and_show_the_unconfigured_state(): void
    {
        $entry = $this->microsoft();
        $this->signIn('access bookings utility', 'manage bookings');
        $path = '/cp/booking/microsoft';
        $this->getJson($path)->assertForbidden();
        $this->getJson($path.'/connect')->assertForbidden();
        $this->getJson($path.'/callback')->assertForbidden();
        $this->patchJson($path, ['read' => [], 'target' => null])->assertForbidden();
        $this->postJson($path.'/resync')->assertForbidden();
        $this->postJson($path.'/'.$entry->microsoft_id.'/calendars/refresh')->assertForbidden();
        $this->deleteJson($path.'/'.$entry->microsoft_id)->assertForbidden();

        $this->signIn('manage booking setup');
        config(['statamic-booking.native.microsoft.client_id' => null]);
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
            ->component('statamic-booking::Microsoft/Index')->where('configured', false)->where('redirectUri', cp_route('booking.microsoft.callback')));
        $this->get($path.'/connect')->assertRedirect(cp_route('booking.microsoft.index'))->assertSessionHas('error');
    }

    private function mappedTo(MicrosoftConnection $account, Booking $booking, string $calendar = 'primary'): MicrosoftEvent
    {
        return MicrosoftEvent::create([
            'booking_external_id' => $booking->external_id, 'microsoft_id' => $account->id, 'microsoft_event_id' => 'old-event',
            'calendar_id' => $calendar, 'transaction_id' => 'tx-old', 'state_hash' => 'old',
        ]);
    }

    public function test_a_target_move_does_not_wait_for_an_old_account_that_needs_reauth(): void
    {
        $booking = $this->book();
        $old = $this->microsoft(['is_target' => false], ['status' => MicrosoftConnection::STATUS_REAUTH]);
        $this->mappedTo($old->account, $booking);
        $new = $this->microsoft(['calendar_id' => 'work', 'read_busy' => false], ['graph_user_id' => 'identity-2', 'email' => 'new@outlook.com']);
        Http::fake([self::API.'/me/calendars/work/events' => Http::response(['id' => 'new-event'], 201)]);

        app(MicrosoftEventSync::class)->sync($booking->external_id);

        $mapping = MicrosoftEvent::query()->sole();
        $this->assertSame('new-event', $mapping->microsoft_event_id);
        $this->assertSame($new->microsoft_id, $mapping->microsoft_id);
        $this->assertCount(0, $this->requests('DELETE', '/events'));
    }

    public function test_cleanup_at_an_old_provider_that_needs_reauth_is_dropped_once_with_a_warning(): void
    {
        $booking = $this->book();
        $this->google();
        $old = $this->microsoft(['is_target' => false], ['status' => MicrosoftConnection::STATUS_REAUTH]);
        $this->mappedTo($old->account, $booking);
        Log::spy();

        ExternalCalendars::removePrevious('google', $booking->external_id);

        $this->assertSame(0, MicrosoftEvent::query()->count());
        $this->assertNull($old->account->fresh()->write_error);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_failing_cleanup_keeps_the_mapping_for_the_next_run_without_blaming_the_old_account(): void
    {
        $booking = $this->book();
        $this->google();
        $old = $this->microsoft(['is_target' => false]);
        $this->mappedTo($old->account, $booking);
        Http::fake([self::API.'/me/events/*' => Http::response([], 503)]);

        ExternalCalendars::removePrevious('google', $booking->external_id);

        $this->assertSame(1, MicrosoftEvent::query()->count());
        $this->assertNull($old->account->fresh()->write_error);
    }

    public function test_the_reauth_moment_is_stored_as_the_account_update_time(): void
    {
        $entry = $this->microsoft(credentials: ['access_expires_at' => now()->subMinute()]);
        MicrosoftConnection::query()->whereKey($entry->microsoft_id)->toBase()->update(['updated_at' => '2026-12-01 00:00:00']);
        $this->travel(3)->hours();
        $marked = CarbonImmutable::now();
        Http::fake([self::TOKEN => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertFalse(app(MicrosoftSync::class)->refresh($entry->account));

        $this->assertSame($marked->toIso8601String(), MicrosoftHealth::since()?->toIso8601String());
    }

    public function test_a_definitive_answer_to_a_retry_clears_the_stored_guest_data_and_a_later_retry_still_works(): void
    {
        $entry = $this->microsoft(['read_busy' => false]);
        Http::fake([
            self::API.self::CALENDAR.'/events' => Http::sequence()->push([], 503)->push([], 400)->push(['id' => 'saved'], 201),
            self::API.self::CALENDAR.'/calendarView*' => Http::response(['value' => []]),
        ]);

        $this->book();
        $mapping = MicrosoftEvent::query()->sole();
        $this->assertNotNull($this->rawPayload($mapping));

        Artisan::call('statamic:booking:microsoft', ['--skip-calendar-list' => true]);
        $this->assertNull($this->rawPayload($mapping), 'guest data must not stay after a definitive rejection');
        $this->assertNull($mapping->fresh()->microsoft_event_id);

        Artisan::call('statamic:booking:microsoft', ['--skip-calendar-list' => true]);
        $creates = $this->requests('POST', '/events');
        $this->assertCount(3, $creates);
        $this->assertSame($mapping->transaction_id, $creates[2]['transactionId']);
        $this->assertSame($creates[0]['subject'], $creates[2]['subject']);
        $this->assertSame('saved', $mapping->fresh()->microsoft_event_id);
        $this->assertNull($this->rawPayload($mapping));
        $this->assertNull($entry->account->fresh()->write_error);
    }

    private function rawPayload(MicrosoftEvent $mapping): mixed
    {
        return DB::table($mapping->getTable())->where('id', $mapping->id)->value('pending_payload');
    }

    public function test_a_rejected_retry_finds_the_event_the_lost_first_request_created(): void
    {
        $this->microsoft(['read_busy' => false]);
        $transaction = null;
        Http::fake(function (Request $request) use (&$transaction) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/calendarView')) {
                return Http::response(['value' => [
                    ['id' => 'other', 'transactionId' => 'someone-else'],
                    ['id' => 'created-earlier', 'transactionId' => $transaction],
                ]]);
            }
            static $posts = 0;

            return ++$posts === 1 ? Http::response([], 503) : Http::response([], 409);
        });

        $this->book();
        $mapping = MicrosoftEvent::query()->sole();
        $transaction = $mapping->transaction_id;
        Artisan::call('statamic:booking:microsoft', ['--skip-calendar-list' => true]);

        $this->assertSame('created-earlier', $mapping->fresh()->microsoft_event_id);
        $this->assertNull($this->rawPayload($mapping));
        $this->assertCount(2, $this->requests('POST', '/events'));
        $window = $this->requests('GET', '/calendarView')[0];
        $this->assertSame('2026-12-08T09:59:00Z', $window['startDateTime']);
        $this->assertSame('2026-12-08T10:31:00Z', $window['endDateTime']);
    }

    public function test_an_empty_calendar_list_keeps_calendars_target_and_ticks(): void
    {
        $entry = $this->microsoft();
        Http::fake([self::API.'/me/calendars?*' => Http::response(['value' => []])]);

        $this->assertFalse(app(MicrosoftSync::class)->refreshCalendars($entry->account));

        $this->assertTrue($entry->fresh()->is_target);
        $this->assertTrue($entry->fresh()->read_busy);
        $this->assertNotNull($entry->account->fresh()->last_error);
    }

    public function test_a_slow_provider_uses_up_the_wait_budget_so_later_ones_are_skipped(): void
    {
        $calls = new \ArrayObject;
        foreach (['slow', 'later'] as $name) {
            $this->app->instance('test.busy.'.$name, new class($name, $calls) implements RefreshesBusySource
            {
                public function __construct(private string $name, private \ArrayObject $calls) {}

                public function busy(CarbonImmutable $from, CarbonImmutable $to): array
                {
                    return [];
                }

                public function refreshStale(int $maxAgeSeconds): void
                {
                    $this->calls[] = $this->name;
                    // No real waiting: the clock jumps nine seconds, as a slow provider would cost.
                    Carbon::setTestNow(Carbon::now()->addSeconds(9));
                    CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(9));
                }
            });
        }
        $this->app->tag(['test.busy.slow', 'test.busy.later'], 'statamic-booking.busy-sources');

        ExternalCalendars::refreshStale(60);

        $this->assertSame(['slow'], $calls->getArrayCopy());
    }

    public function test_pruning_a_booking_removes_its_calendar_mappings_and_stored_guest_data(): void
    {
        config(['statamic-booking.keep_days' => 30]);
        $account = $this->microsoft(['is_target' => false])->account;
        $old = $this->book('2026-12-08T10:00:00Z');
        $this->travel(60)->days();
        MicrosoftEvent::create(['booking_external_id' => $old->external_id, 'microsoft_id' => $account->id, 'calendar_id' => 'primary',
            'transaction_id' => 'tx', 'state_hash' => '', 'pending_payload' => ['subject' => 'Maria']]);
        GoogleEvent::create(['booking_external_id' => $old->external_id, 'google_event_id' => 'g', 'calendar_id' => 'c', 'state_hash' => 'x']);
        MicrosoftEvent::create(['booking_external_id' => 'unrelated', 'microsoft_id' => $account->id, 'calendar_id' => 'primary',
            'transaction_id' => 'tx2', 'state_hash' => '']);

        Artisan::call('statamic:booking:prune');

        $this->assertSame(0, Booking::query()->count());
        $this->assertSame(['unrelated'], MicrosoftEvent::query()->pluck('booking_external_id')->all());
        $this->assertSame(0, GoogleEvent::query()->count());
    }

    public function test_connecting_and_resyncing_work_before_the_catch_up_column_is_migrated(): void
    {
        // The DDL first: on MySQL it commits, the next test starts from a fresh schema again.
        Schema::table((new MicrosoftConnection)->getTable(), fn (Blueprint $table) => $table->dropColumn('catch_up_since'));
        $this->restartTransaction();
        $this->schemaWasChanged();
        $this->signIn('manage booking setup');
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'personal', 'refresh_token' => 'refresh-1', 'scope' => MicrosoftClient::SCOPES]),
            self::API.'/me?*' => Http::response(['id' => 'identity-1', 'mail' => 'personal@outlook.com']),
            self::API.'/me/calendars?*' => Http::response(['value' => $this->calendarList()]),
            self::API.'/me/calendars/*/calendarView*' => Http::response(['value' => []]),
        ]);

        $this->withSession([self::STATE => 'expected'])->get('/cp/booking/microsoft/callback?code=personal&state=expected')
            ->assertRedirect(cp_route('booking.microsoft.index'))->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(1, MicrosoftConnection::accounts()->count());

        $this->post(cp_route('booking.microsoft.resync'))->assertRedirect()->assertSessionMissing('error');
        $this->get('/cp/booking/microsoft')->assertOk();
    }
}

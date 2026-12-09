<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\CalDav\CalDavAlert;
use Goldnead\StatamicBooking\Native\CalDav\CalDavClient;
use Goldnead\StatamicBooking\Native\CalDav\CalDavEventSync;
use Goldnead\StatamicBooking\Native\CalDav\CalDavException;
use Goldnead\StatamicBooking\Native\CalDav\CalDavHealth;
use Goldnead\StatamicBooking\Native\CalDav\CalDavSync;
use Goldnead\StatamicBooking\Native\CalDav\CalDavXml;
use Goldnead\StatamicBooking\Native\CalDav\SyncCalDavEvent;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Feeds\HostResolver;
use Goldnead\StatamicBooking\Native\Feeds\IcsBusy;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * CalDAV against an in-memory server that answers like iCloud does: the entered address names a principal,
 * the calendar home lives on another host of the same site (`p12-caldav.icloud.com:443`), calendars come as a
 * multistatus with mixed component sets and privileges, and calendar object resources obey If-Match and
 * If-None-Match (RFC 7232).
 */
class CalDavCalendarTest extends TestCase
{
    private const SERVER = 'https://caldav.icloud.com/';

    private const HOME = 'https://p12-caldav.icloud.com/123456/calendars/';

    private const CAL = self::HOME.'home/';

    private const USER = 'adrian@icloud.com';

    private const PASSWORD = 'abcd-efgh-ijkl-mnop';

    private EventType $type;

    /** @var array<string, array{body: string, etag: string}> Calendar object resources by path. */
    private array $store = [];

    /** @var list<string> iCalendar texts the REPORT answers with. */
    private array $report = [];

    /** @var list<string> */
    private array $logged = [];

    private int $etags = 0;

    /** A closure that may answer before the server does: fn (Request, string $method, string $path): ?PromiseInterface|Response */
    private $before = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung', 'title' => 'Erstgespräch', 'duration_minutes' => 30,
            'min_notice_minutes' => 60, 'slot_interval_minutes' => 15, 'location_value' => 'https://meet.example.com',
        ]);
        $this->app->bind(HostResolver::class, fn () => new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'internal.example', 'intranet.cal.example.com' => ['10.0.0.5'],
                    default => ['93.184.215.14'],
                };
            }
        });
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $this->logged[] = $log->message.' '.json_encode($log->context);
        });
    }

    // ---------------------------------------------------------------- Helpers

    private function signIn(string ...$permissions): void
    {
        config(['statamic.editions.pro' => true]);
        $role = Role::make('caldav-test-'.uniqid())->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    private function caldav(array $settings = [], array $credentials = []): CalDavCalendarEntry
    {
        $account = CalDavConnection::create($credentials + [
            'label' => 'iCloud', 'server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD,
            'home_url' => self::HOME, 'connected_at' => now(),
        ]);

        return CalDavCalendarEntry::create($settings + [
            'caldav_id' => $account->id, 'url' => self::CAL, 'summary' => 'Privat', 'writable' => true,
            'read_busy' => true, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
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

    private function microsoft(bool $isTarget = true): MicrosoftCalendarEntry
    {
        $account = MicrosoftConnection::create([
            'graph_user_id' => 'identity-1', 'email' => 'host@outlook.com', 'scope' => MicrosoftClient::SCOPES,
            'access_token' => 'access-token-1', 'refresh_token' => 'refresh-token-1',
            'access_expires_at' => now()->addHour(), 'connected_at' => now(),
        ]);

        return MicrosoftCalendarEntry::create([
            'microsoft_id' => $account->id, 'calendar_id' => 'primary', 'summary' => 'Outlook Calendar',
            'is_primary' => true, 'writable' => true, 'is_target' => $isTarget,
        ]);
    }

    private function book(string $at = '2026-12-08T10:00:00Z'): Booking
    {
        return app(BookingService::class)->book($this->type, CarbonImmutable::parse($at), [
            'name' => 'Maria', 'email' => 'guest@example.com', 'timezone' => 'Europe/Berlin',
        ])['booking'];
    }

    /** @return list<Request> */
    private function requests(string $method, ?string $contains = null): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === $method && ($contains === null || str_contains($request->url(), $contains)))
            ->pluck(0)->all();
    }

    private function basic(): string
    {
        return 'Basic '.base64_encode(self::USER.':'.self::PASSWORD);
    }

    private function multistatus(string $responses): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><D:multistatus xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav" xmlns:CS="http://calendarserver.org/ns/">'
            .$responses.'</D:multistatus>';
    }

    private function response(string $href, string $prop, string $status = 'HTTP/1.1 200 OK', string $missing = ''): string
    {
        return '<D:response><D:href>'.$href.'</D:href><D:propstat><D:prop>'.$prop.'</D:prop><D:status>'.$status.'</D:status></D:propstat>'
            .($missing === '' ? '' : '<D:propstat><D:prop>'.$missing.'</D:prop><D:status>HTTP/1.1 404 Not Found</D:status></D:propstat>')
            .'</D:response>';
    }

    private function xml(string $body, int $status = 207)
    {
        return Http::response($body, $status, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function calendarList(): string
    {
        $write = '<D:current-user-privilege-set><D:privilege><D:read/></D:privilege><D:privilege><D:write/></D:privilege></D:current-user-privilege-set>';
        $read = '<D:current-user-privilege-set><D:privilege><D:read/></D:privilege></D:current-user-privilege-set>';
        $events = '<C:supported-calendar-component-set><C:comp name="VEVENT"/></C:supported-calendar-component-set>';

        return $this->multistatus(
            $this->response('/123456/calendars/', '<D:resourcetype><D:collection/></D:resourcetype>')
            .$this->response('/123456/calendars/home/', '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype><D:displayname>Privat</D:displayname>'.$events.$write)
            .$this->response('/123456/calendars/work/', '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype><D:displayname>Arbeit</D:displayname>'.$events.$read)
            .$this->response('/123456/calendars/reminders/', '<D:resourcetype><D:collection/><C:calendar/></D:resourcetype><D:displayname>Erinnerungen</D:displayname><C:supported-calendar-component-set><C:comp name="VTODO"/></C:supported-calendar-component-set>'.$write)
            .$this->response('/123456/calendars/inbox/', '<D:resourcetype><D:collection/><C:schedule-inbox/></D:resourcetype>')
        );
    }

    /**
     * An in-memory CalDAV server. `$this->before` may answer first (failures); `$this->store` holds the
     * calendar object resources, `$this->report` the events the REPORT returns.
     */
    private function server(): void
    {
        Http::fake(function (Request $request) {
            $method = $request->method();
            $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));
            $body = $request->body();

            if ($this->before !== null && ($answer = ($this->before)($request, $method, $path)) !== null) {
                return $answer;
            }

            if ($method === 'PROPFIND' && $path === '/') {
                return $this->xml($this->multistatus($this->response('/', '<D:current-user-principal><D:href>/123456/principal/</D:href></D:current-user-principal>', missing: '<C:calendar-home-set/>')));
            }

            if ($method === 'PROPFIND' && $path === '/123456/principal/') {
                // iCloud names the home with an explicit :443 on a host of its own.
                return $this->xml($this->multistatus($this->response('/123456/principal/', '<C:calendar-home-set><D:href>https://p12-caldav.icloud.com:443/123456/calendars/</D:href></C:calendar-home-set>')));
            }

            if ($method === 'PROPFIND' && $path === '/123456/calendars/') {
                return $this->xml($this->calendarList());
            }

            if ($method === 'PROPFIND' && str_ends_with($path, '/home/') && str_contains($body, 'getctag')) {
                return $this->xml($this->multistatus($this->response($path, '<CS:getctag>ctag-'.count($this->report).'</CS:getctag>', missing: '<D:sync-token/>')));
            }

            if ($method === 'REPORT' && str_ends_with($path, '/home/')) {
                $entries = '';
                foreach ($this->report as $index => $ics) {
                    $entries .= $this->response($path.'e'.$index.'.ics', '<D:getetag>"r'.$index.'"</D:getetag><C:calendar-data><![CDATA['.$ics.']]></C:calendar-data>');
                }

                return $this->xml($this->multistatus($entries));
            }

            if (isset($this->store[$path]) || str_contains($path, '/home/booking-')) {
                return $this->resource($request, $method, $path, $body);
            }

            return Http::response('', 404);
        });
    }

    private function resource(Request $request, string $method, string $path, string $body)
    {
        $exists = isset($this->store[$path]);

        switch ($method) {
            case 'PUT':
                if ($request->hasHeader('If-None-Match') && $exists) {
                    return Http::response('', 412);
                }
                if ($request->hasHeader('If-Match') && (! $exists || $this->store[$path]['etag'] !== $request->header('If-Match')[0])) {
                    return Http::response('', $exists ? 412 : 404);
                }
                $this->store[$path] = ['body' => $body, 'etag' => '"e'.++$this->etags.'"'];

                return Http::response('', $exists ? 204 : 201, ['ETag' => $this->store[$path]['etag']]);
            case 'DELETE':
                if (! $exists) {
                    return Http::response('', 404);
                }
                if ($request->hasHeader('If-Match') && $this->store[$path]['etag'] !== $request->header('If-Match')[0]) {
                    return Http::response('', 412);
                }
                unset($this->store[$path]);

                return Http::response('', 204);
            case 'PROPFIND':
                return $exists
                    ? $this->xml($this->multistatus($this->response($path, '<D:getetag>'.$this->store[$path]['etag'].'</D:getetag>')))
                    : Http::response('', 404);
        }

        return Http::response('', 405);
    }

    private function ics(string $events, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n".$extra.$events."END:VCALENDAR\r\n";
    }

    private function vevent(string $uid, string $lines): string
    {
        return "BEGIN:VEVENT\r\nUID:".$uid."\r\nDTSTAMP:20261201T000000Z\r\n".$lines."\r\nEND:VEVENT\r\n";
    }

    // ---------------------------------------------------------------- Discovery and login

    public function test_adding_an_account_discovers_the_calendars_across_hosts_and_stores_the_login_encrypted(): void
    {
        $this->signIn('manage booking setup');
        $this->server();

        $this->post('/cp/booking/caldav', [
            'label' => 'Mein iCloud', 'server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD,
        ])->assertRedirect(cp_route('booking.caldav.index'))->assertSessionHas('success')->assertSessionMissing('error');

        // current-user-principal on the entered address, calendar-home-set on the principal, the list on the home (another host).
        $propfinds = $this->requests('PROPFIND');
        $this->assertSame(
            ['https://caldav.icloud.com/', 'https://caldav.icloud.com/123456/principal/', self::HOME],
            // (the explicit :443 of the answer is the default port and is dropped)
            array_map(fn (Request $request) => $request->url(), $propfinds),
        );
        $this->assertSame('0', $propfinds[0]->header('Depth')[0]);
        // A new account must not take over the bookings from before it on its own: the host confirms that.
        $this->assertNotNull(CalDavConnection::query()->firstOrFail()->catch_up_since);
        $this->assertSame('1', $propfinds[2]->header('Depth')[0]);
        $this->assertStringContainsString('current-user-principal', $propfinds[0]->body());
        $this->assertStringContainsString('supported-calendar-component-set', $propfinds[2]->body());
        $this->assertStringContainsString('current-user-privilege-set', $propfinds[2]->body());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame($this->basic(), $request->header('Authorization')[0]);
        }

        $account = CalDavConnection::query()->firstOrFail();
        $this->assertSame('Mein iCloud', $account->label);
        $this->assertSame(self::HOME, $account->home_url);
        $this->assertSame('https://caldav.icloud.com/123456/principal/', $account->principal_url);
        $this->assertSame(self::PASSWORD, $account->password);
        $this->assertNotSame(self::PASSWORD, DB::table($account->getTable())->value('password'));
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($account->toArray()));

        // Only calendars that hold events; a read-only one is listed but cannot be the target. Nothing is ticked yet.
        $calendars = CalDavCalendarEntry::query()->orderBy('url')->get();
        $this->assertSame(['Privat', 'Arbeit'], $calendars->sortByDesc('writable')->values()->pluck('summary')->all());
        $this->assertSame([true, false], $calendars->sortByDesc('writable')->values()->pluck('writable')->all());
        $this->assertSame([false, false], $calendars->pluck('read_busy')->all());
        $this->assertNull(TargetCalendar::current());
    }

    public function test_a_server_that_does_not_answer_the_entered_address_is_asked_at_the_well_known_address(): void
    {
        $this->signIn('manage booking setup');
        $this->server();
        $this->before = function (Request $request, string $method, string $path) {
            if ($path === '/') {
                return Http::response('', 404);
            }
            if ($path === '/.well-known/caldav') {
                return $this->xml($this->multistatus($this->response('/.well-known/caldav', '<C:calendar-home-set><D:href>'.self::HOME.'</D:href></C:calendar-home-set>')));
            }

            return null;
        };

        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD])
            ->assertSessionHas('success');

        $this->assertSame(self::HOME, CalDavConnection::query()->firstOrFail()->home_url);
        $this->assertSame(2, CalDavCalendarEntry::query()->count());
    }

    public function test_a_wrong_password_saves_nothing_and_is_never_repeated_back(): void
    {
        $this->signIn('manage booking setup');
        Http::fake(['*' => Http::response('Unauthorized '.self::PASSWORD, 401)]);

        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD])
            ->assertSessionHas('error');

        $this->assertSame(0, CalDavConnection::query()->count());
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(session()->all()));
        $this->assertStringNotContainsString(self::PASSWORD, implode("\n", $this->logged));
        Http::assertSentCount(1);
    }

    public function test_server_addresses_are_checked_like_a_calendar_subscription(): void
    {
        $this->signIn('manage booking setup');
        Http::fake();

        // Not https: refused by the form.
        $this->post('/cp/booking/caldav', ['server_url' => 'http://caldav.icloud.com/', 'username' => 'a', 'password' => 'b'])
            ->assertSessionHasErrors('server_url');
        // Resolves to a private address.
        $this->post('/cp/booking/caldav', ['server_url' => 'https://internal.example/dav/', 'username' => 'a', 'password' => 'b'])
            ->assertSessionHas('error');
        // A literal loopback address, and an address with credentials in it.
        $this->post('/cp/booking/caldav', ['server_url' => 'https://127.0.0.1/', 'username' => 'a', 'password' => 'b'])->assertSessionHas('error');
        $this->post('/cp/booking/caldav', ['server_url' => 'https://user:pass@caldav.icloud.com/', 'username' => 'a', 'password' => 'b'])->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertSame(0, CalDavConnection::query()->count());

        // A server in the LAN is allowed once the host says so (same switch as for subscriptions).
        config(['statamic-booking.native.feeds.allow_private_hosts' => true]);
        $this->post('/cp/booking/caldav', ['server_url' => 'https://internal.example/dav/', 'username' => 'a', 'password' => 'b'])
            ->assertSessionHas('error');
        $this->assertNotEmpty($this->requests('PROPFIND'));
    }

    public function test_the_login_never_follows_a_redirect_to_another_site_or_a_private_address(): void
    {
        $this->signIn('manage booking setup');
        $location = 'https://evil.example.org/steal';
        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://cal.example.com/')
            ? Http::response('', 302, ['Location' => $location]) : Http::response('', 500));

        $this->post('/cp/booking/caldav', ['server_url' => 'https://cal.example.com/dav/', 'username' => 'a', 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, 'evil')));
        $first = count($this->requests('PROPFIND'));

        // A host of the same site that resolves to a private address is refused by the address check.
        $location = 'https://intranet.cal.example.com/dav/';
        $this->post('/cp/booking/caldav', ['server_url' => 'https://cal.example.com/dav/', 'username' => 'a', 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, 'intranet')));
        $this->assertCount($first * 2, $this->requests('PROPFIND'));
        $this->assertSame(0, CalDavConnection::query()->count());
    }

    public function test_a_calendar_home_on_a_foreign_site_never_receives_the_login(): void
    {
        $this->signIn('manage booking setup');
        $this->server();
        $this->before = fn (Request $request, string $method, string $path) => $path === '/123456/principal/'
            ? $this->xml($this->multistatus($this->response($path, '<C:calendar-home-set><D:href>https://evil.example.org/calendars/</D:href></C:calendar-home-set>')))
            : null;

        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD])
            ->assertSessionHas('error');

        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), Http::recorded()->pluck(0)->all()), fn (string $url) => str_contains($url, 'evil')));
        $this->assertSame(0, CalDavConnection::query()->count());
    }

    public function test_a_redirect_inside_the_same_site_is_followed_with_the_login_and_the_method(): void
    {
        $this->signIn('manage booking setup');
        $this->server();
        $this->before = fn (Request $request, string $method, string $path) => $path === '/' && $request->url() === 'https://caldav.icloud.com/'
            ? Http::response('', 301, ['Location' => 'https://p12-caldav.icloud.com/'])
            : null;

        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD])
            ->assertSessionHas('success');

        $first = $this->requests('PROPFIND')[0];
        $second = $this->requests('PROPFIND')[1];
        $this->assertSame('https://p12-caldav.icloud.com/', $second->url());
        $this->assertSame($first->body(), $second->body());
        $this->assertSame($this->basic(), $second->header('Authorization')[0]);
    }

    public function test_the_login_goes_only_to_the_entered_host_and_never_to_other_tenants_of_a_shared_suffix(): void
    {
        $this->signIn('manage booking setup');
        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://mine.duckdns.org/')
            ? Http::response('', 302, ['Location' => 'https://other.duckdns.org/dav/'])
            : Http::response('', 500));

        $this->post('/cp/booking/caldav', ['server_url' => 'https://mine.duckdns.org/dav/', 'username' => 'a', 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, 'other.')));

        $location = 'https://evil.github.io/dav/';
        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://mine.github.io/')
            ? Http::response('', 302, ['Location' => $location]) : Http::response('', 500));
        $this->post('/cp/booking/caldav', ['server_url' => 'https://mine.github.io/dav/', 'username' => 'a', 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, 'evil.')));
    }

    public function test_hosts_named_in_the_config_receive_the_login_and_a_look_alike_of_icloud_does_not(): void
    {
        $this->signIn('manage booking setup');
        config(['statamic-booking.native.caldav.allowed_hosts' => ['dav.partner.example']]);
        $this->server();
        $this->before = fn (Request $request, string $method, string $path) => $path === '/' && $request->url() === 'https://caldav.icloud.com/'
            ? Http::response('', 301, ['Location' => 'https://evil-caldav.icloud.com.example.org/'])
            : null;
        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, 'evil')));

        // A host from the list is allowed, an iCloud look-alike (pNN-caldav.icloud.com.example.org, p1x-...) is not.
        $this->before = fn (Request $request, string $method, string $path) => $path === '/' && $request->url() === 'https://caldav.icloud.com/'
            ? Http::response('', 301, ['Location' => 'https://dav.partner.example/'])
            : null;
        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD]);
        $this->assertContains('https://dav.partner.example/', array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')));
    }

    public function test_the_login_never_goes_to_another_port_of_the_same_host(): void
    {
        $this->signIn('manage booking setup');
        Http::fake(fn (Request $request) => str_starts_with($request->url(), 'https://cal.example.com/')
            ? Http::response('', 302, ['Location' => 'https://cal.example.com:8443/dav/'])
            : Http::response('', 500));

        $this->post('/cp/booking/caldav', ['server_url' => 'https://cal.example.com/dav/', 'username' => 'a', 'password' => self::PASSWORD])
            ->assertSessionHas('error');
        $this->assertSame([], array_filter(array_map(fn (Request $request) => $request->url(), $this->requests('PROPFIND')), fn (string $url) => str_contains($url, '8443')));
    }

    public function test_only_the_listed_ports_may_be_entered_and_the_refusal_does_not_tell_open_from_closed(): void
    {
        $this->signIn('manage booking setup');
        Http::fake(fn () => Http::response('', 500));

        $this->post('/cp/booking/caldav', ['server_url' => 'https://cal.example.com:22/dav/', 'username' => 'a', 'password' => 'b'])
            ->assertSessionHas('error');
        $this->assertSame([], $this->requests('PROPFIND'));

        config(['statamic-booking.native.caldav.allowed_ports' => [443, 8443]]);
        $this->post('/cp/booking/caldav', ['server_url' => 'https://cal.example.com:8443/dav/', 'username' => 'a', 'password' => 'b']);
        $this->assertNotEmpty($this->requests('PROPFIND'));
    }

    public function test_a_server_that_answers_without_calendar_data_looks_the_same_as_one_that_is_not_there(): void
    {
        $this->signIn('manage booking setup');
        $account = new CalDavConnection(['server_url' => 'https://cal.example.com/', 'username' => 'a', 'password' => 'b']);

        Http::fake(fn () => Http::response('<html>nginx</html>', 200));
        try {
            app(CalDavClient::class)->discover($account);
            $this->fail('expected an exception');
        } catch (CalDavException $answered) {
        }

        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));
        try {
            app(CalDavClient::class)->discover($account);
            $this->fail('expected an exception');
        } catch (CalDavException $refused) {
        }

        $this->assertSame($refused->getMessage(), $answered->getMessage());
    }

    public function test_a_document_type_declaration_is_refused_in_any_encoding(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE foo [<!ENTITY x "y">]><D:multistatus xmlns:D="DAV:"/>';
        $utf16 = "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');

        $this->expectException(\RuntimeException::class);
        CalDavXml::multistatus($utf16);
    }

    // ---------------------------------------------------------------- Reading busy times

    public function test_busy_times_come_from_the_report_with_series_zones_and_the_ignored_kinds(): void
    {
        $entry = $this->caldav(['fetched_at' => null, 'busy' => null]);
        $own = CalDavEvent::create([
            'booking_external_id' => 'own-booking', 'caldav_id' => $entry->caldav_id, 'calendar_url' => self::CAL,
            'uid' => 'booking-own-booking@localhost', 'href' => self::CAL.'booking-own-booking.ics', 'state_hash' => 'x',
        ]);
        $this->report = [
            $this->ics($this->vevent('plain', "DTSTART:20261208T100000Z\r\nDTEND:20261208T103000Z\r\nSUMMARY:Arzt")),
            // A weekly series from the 1st: the 8th counts, the 15th is excluded.
            $this->ics($this->vevent('series', "DTSTART:20261201T130000Z\r\nDTEND:20261201T140000Z\r\nRRULE:FREQ=WEEKLY;COUNT=4\r\nEXDATE:20261215T130000Z")),
            $this->ics($this->vevent('free', "DTSTART:20261208T110000Z\r\nDTEND:20261208T113000Z\r\nTRANSP:TRANSPARENT")),
            $this->ics($this->vevent('cancelled', "DTSTART:20261208T120000Z\r\nDTEND:20261208T123000Z\r\nSTATUS:CANCELLED")),
            $this->ics($this->vevent('zone', "DTSTART;TZID=Europe/Berlin:20261208T150000\r\nDTEND;TZID=Europe/Berlin:20261208T160000")),
            $this->ics($this->vevent('allday', "DTSTART;VALUE=DATE:20261209\r\nDTEND;VALUE=DATE:20261210")),
            // The addon's own event for a booking never closes its own slot.
            $this->ics($this->vevent($own->uid, "DTSTART:20261208T083000Z\r\nDTEND:20261208T090000Z")),
        ];
        $this->server();

        $this->assertTrue(app(CalDavSync::class)->refresh($entry->account));

        $report = $this->requests('REPORT')[0];
        $this->assertSame(self::CAL, $report->url());
        $this->assertSame('1', $report->header('Depth')[0]);
        $this->assertSame($this->basic(), $report->header('Authorization')[0]);
        // From the start of yesterday (UTC) for the horizon of 90 days plus one.
        $this->assertStringContainsString('<c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range start="20261206T000000Z" end="20270307T000000Z"/>', $report->body());
        $this->assertStringContainsString('<c:calendar-data/>', $report->body());

        $slots = app(SlotFinder::class);
        foreach (['2026-12-08T10:00:00Z', '2026-12-08T13:00:00Z', '2026-12-08T14:00:00Z', '2026-12-08T14:30:00Z', '2026-12-09T10:00:00Z'] as $at) {
            $this->assertFalse($slots->isFree($this->type, CarbonImmutable::parse($at)), $at);
        }
        foreach (['2026-12-08T09:00:00Z', '2026-12-08T11:00:00Z', '2026-12-08T12:00:00Z', '2026-12-08T15:00:00Z', '2026-12-08T08:30:00Z'] as $at) {
            $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse($at)), $at);
        }
        // The 15th: the excluded occurrence of the series.
        $this->assertTrue($slots->isFree($this->type, CarbonImmutable::parse('2026-12-15T13:00:00Z')));
        $this->assertNotNull($entry->fresh()->fetched_at);
        $this->assertSame('ctag-7', $entry->fresh()->ctag);
    }

    public function test_an_unchanged_collection_tag_skips_the_report_and_a_changed_one_reads_again(): void
    {
        $entry = $this->caldav(['fetched_at' => null, 'busy' => null]);
        $this->report = [$this->ics($this->vevent('plain', "DTSTART:20261208T100000Z\r\nDTEND:20261208T103000Z"))];
        $this->server();
        $sync = app(CalDavSync::class);

        $this->assertTrue($sync->refresh($entry->account));
        $this->travelTo(CarbonImmutable::parse('2026-12-07T09:00:00Z'));
        $this->assertTrue($sync->refresh($entry->account));
        $this->assertCount(1, $this->requests('REPORT'));
        $this->assertCount(2, $this->requests('PROPFIND'));
        $this->assertTrue($entry->fresh()->fetched_at->equalTo(CarbonImmutable::parse('2026-12-07T09:00:00Z')));
        $this->assertFalse(app(SlotFinder::class)->isFree($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z')));

        // The server's tag changes (here: one more event, the fake derives the tag from the count).
        $this->report[] = $this->ics($this->vevent('second', "DTSTART:20261208T120000Z\r\nDTEND:20261208T123000Z"));
        $this->assertTrue($sync->refresh($entry->account));
        $this->assertCount(2, $this->requests('REPORT'));
        $this->assertFalse(app(SlotFinder::class)->isFree($this->type, CarbonImmutable::parse('2026-12-08T12:00:00Z')));

        // The next day the window has moved: the copy is read again although the tag is the same.
        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:00:00Z'));
        $this->assertTrue($sync->refresh($entry->account));
        $this->assertCount(3, $this->requests('REPORT'));
    }

    public function test_a_failed_read_keeps_the_last_complete_copy_and_garbage_does_not_pass_for_an_empty_calendar(): void
    {
        $busy = [['2026-12-08T10:00:00+00:00', '2026-12-08T11:00:00+00:00']];
        $entry = $this->caldav(['busy' => $busy, 'fetched_at' => now()->subHour()]);
        $this->server();
        $this->before = fn (Request $request, string $method) => $method === 'REPORT' ? Http::response('', 503, ['Retry-After' => '60']) : null;

        $this->assertFalse(app(CalDavSync::class)->refresh($entry->account));
        $this->assertSame($busy, $entry->fresh()->busy);
        $this->assertStringContainsString('503', (string) $entry->fresh()->last_error);
        $this->assertTrue($entry->fresh()->fetched_at->equalTo(now()->subHour()));

        $this->before = null;
        $this->report = [$this->ics("BEGIN:VEVENT\r\nUID:broken\r\nDTSTART:not-a-date\r\nEND:VEVENT\r\n")];
        $this->assertFalse(app(CalDavSync::class)->refresh($entry->account->fresh()));
        $this->assertSame($busy, $entry->fresh()->busy);
        $this->assertNotNull($entry->fresh()->last_error);
    }

    public function test_a_missing_class_is_a_bug_to_report_and_not_an_event_that_could_not_be_read(): void
    {
        $entry = $this->caldav();
        $this->server();
        $this->report = [$this->ics($this->vevent('one', "DTSTART:20261208T100000Z\r\nDTEND:20261208T110000Z"))];
        // The parser class is not there (a vendor folder without sabre/vobject): that is an Error, not a bad calendar.
        $this->app->bind(IcsBusy::class, fn () => new class extends IcsBusy
        {
            public function parse(string $body, CarbonImmutable $from, CarbonImmutable $to, array $skipUids = [], ?string $timezone = null): array
            {
                throw new \Error('Class "Sabre\VObject\Parser\MimeDir" not found');
            }
        });

        $this->assertFalse(app(CalDavSync::class)->refresh($entry->account));

        $this->assertNotSame(__('statamic-booking::cp.caldav_invalid_events'), $entry->fresh()->last_error, 'the server did nothing wrong');
        $this->assertNotEmpty(array_filter($this->logged, fn (string $line) => str_contains($line, 'MimeDir')), 'the error reaches the log');
    }

    public function test_a_refused_login_while_reading_asks_for_a_new_password_and_stops_trying(): void
    {
        $entry = $this->caldav();
        // 401 for the first account, 403 for the second: both count as a refused login on a read.
        Http::fake(fn (Request $request) => str_contains(base64_decode(substr($request->header('Authorization')[0], 6)), 'second@')
            ? Http::response('', 403) : Http::response('', 401));

        $this->assertFalse(app(CalDavSync::class)->refresh($entry->account));
        $this->assertSame(CalDavConnection::STATUS_REAUTH, $entry->account->fresh()->status);
        $this->assertSame(CalDavHealth::REAUTH, CalDavHealth::reason($entry->fresh()));
        $this->assertFalse(app(CalDavSync::class)->refresh($entry->account->fresh()));
        Http::assertSentCount(1);

        $other = $this->caldav(['url' => self::HOME.'work/', 'is_target' => false], ['username' => 'second@icloud.com']);
        $this->assertFalse(app(CalDavSync::class)->refresh($other->account));
        $this->assertSame(CalDavConnection::STATUS_REAUTH, $other->account->fresh()->status);
    }

    public function test_slots_apply_the_health_policy_and_the_host_is_alerted_once_per_outage(): void
    {
        Mail::fake();
        $entry = $this->caldav(['fetched_at' => null]);
        $date = CarbonImmutable::parse('2026-12-08');
        $slots = app(SlotFinder::class);

        $this->assertSame([], $slots->slots($this->type, $date, $date));
        $this->assertTrue(FeedHealth::anyBlocking());
        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->assertNotSame([], $slots->slots($this->type, $date, $date));
        $this->assertFalse(FeedHealth::anyBlocking());
        $alert = app(CalDavAlert::class);
        $alert->check();
        Mail::assertNothingQueued();

        config(['statamic-booking.native.feeds.when_unhealthy' => 'block']);
        $alert->check();
        $alert->check();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->label === 'Apple / iCloud (CalDAV)' && $mail->hasTo('host@example.com'));

        $entry->update(['fetched_at' => now()]);
        $alert->check();
        $entry->update(['fetched_at' => null]);
        $alert->check();
        Mail::assertQueuedCount(2);

        // A calendar that is not ticked has nothing to be unhealthy about.
        $entry->update(['read_busy' => false]);
        $this->assertFalse(FeedHealth::anyBlocking());
    }

    public function test_booking_refreshes_stale_caldav_data_before_reserving_the_slot(): void
    {
        $this->caldav(['fetched_at' => now()->subMinutes(2), 'is_target' => false]);
        $this->report = [$this->ics($this->vevent('plain', "DTSTART:20261208T100000Z\r\nDTEND:20261208T103000Z"))];
        $this->server();

        $this->expectException(SlotTakenException::class);
        try {
            $this->book();
        } finally {
            $this->assertCount(1, $this->requests('REPORT'));
        }
    }

    // ---------------------------------------------------------------- Writing

    public function test_writes_follow_commit_confirmation_rescheduling_and_cancellation(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->type->update(['requires_confirmation' => true]);
        config(['statamic-booking.native.caldav.mark_busy' => true]);
        $this->server();

        DB::beginTransaction();
        $old = $this->book();
        Http::assertNothingSent();
        DB::commit();

        $put = $this->requests('PUT')[0];
        $path = '/123456/calendars/home/booking-'.$old->external_id.'.ics';
        $this->assertSame('https://p12-caldav.icloud.com'.$path, $put->url());
        $this->assertSame('*', $put->header('If-None-Match')[0]);
        $this->assertFalse($put->hasHeader('If-Match'));
        $this->assertStringStartsWith('text/calendar', $put->header('Content-Type')[0]);
        $this->assertSame($this->basic(), $put->header('Authorization')[0]);
        $text = str_replace("\r\n ", '', $put->body());
        $this->assertStringContainsString('UID:booking-'.$old->external_id.'@', $text);
        $this->assertStringContainsString('DTSTART:20261208T100000Z', $text);
        $this->assertStringContainsString('DTEND:20261208T103000Z', $text);
        $this->assertStringContainsString('SUMMARY:(request) Erstgespräch with Maria', $text);
        $this->assertStringContainsString('LOCATION:https://meet.example.com', $text);
        $this->assertStringContainsString('STATUS:TENTATIVE', $text);
        $this->assertStringContainsString('TRANSP:OPAQUE', $text);
        $this->assertStringContainsString('DTSTAMP:', $text);
        $this->assertStringNotContainsString('ATTENDEE', $text);
        $this->assertStringNotContainsString('ORGANIZER', $text);
        $this->assertStringNotContainsString('METHOD', $text);

        $mapping = CalDavEvent::query()->firstOrFail();
        $this->assertSame('"e1"', $mapping->etag);
        $this->assertSame('booking-'.$old->external_id.'@localhost', $mapping->uid);

        // Confirmation changes the event in place, with the ETag the server gave.
        $service = app(BookingService::class);
        $service->confirm($old);
        $change = $this->requests('PUT')[1];
        $this->assertSame('"e1"', $change->header('If-Match')[0]);
        $this->assertFalse($change->hasHeader('If-None-Match'));
        $this->assertStringContainsString('STATUS:CONFIRMED', $change->body());
        $this->assertSame('"e2"', $mapping->fresh()->etag);

        // Rescheduling is a new booking: the old resource goes (with its ETag), a new one comes.
        $new = $service->reschedule($old->fresh(), CarbonImmutable::parse('2026-12-09T10:00:00Z'))['booking'];
        $delete = $this->requests('DELETE')[0];
        $this->assertSame('"e2"', $delete->header('If-Match')[0]);
        $this->assertStringContainsString('booking-'.$old->external_id.'.ics', $delete->url());
        $this->assertSame([$new->external_id], CalDavEvent::query()->pluck('booking_external_id')->all());
        $this->assertCount(1, $this->store);

        $service->confirm($new);
        $service->cancelByHost($new->fresh());
        $this->assertCount(2, $this->requests('DELETE'));
        $this->assertSame([], $this->store);
        $this->assertSame(0, CalDavEvent::query()->count());
    }

    public function test_free_events_are_transparent_by_default(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();

        $this->book();

        $this->assertStringContainsString('TRANSP:TRANSPARENT', $this->requests('PUT')[0]->body());
        $this->assertStringContainsString('STATUS:CONFIRMED', $this->requests('PUT')[0]->body());
    }

    public function test_a_lost_answer_is_retried_without_a_second_event(): void
    {
        $entry = $this->caldav(['read_busy' => false]);
        $this->server();
        $lost = true;
        $this->before = function (Request $request, string $method, string $path) use (&$lost) {
            if ($method === 'PUT' && $lost) {
                $lost = false;
                // The server stores the event, the answer never arrives.
                $this->store[$path] = ['body' => $request->body(), 'etag' => '"e'.++$this->etags.'"'];

                return Http::response('', 503, ['Retry-After' => '30']);
            }

            return null;
        };

        $booking = $this->book();

        // The booking stands, the failure is reported on the account and not thrown.
        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $this->assertStringContainsString('503', (string) $entry->account->fresh()->write_error);
        // The link exists without a confirmed state, so a cancellation in between would find the event.
        $this->assertSame('', CalDavEvent::query()->firstOrFail()->state_hash);
        $this->assertCount(1, $this->store);

        // The catch-up writes again: 412 for If-None-Match, then the state is read and the event brought to the wanted one.
        $this->assertSame(0, Artisan::call('statamic:booking:caldav'));
        $puts = $this->requests('PUT');
        $this->assertCount(3, $puts);
        $this->assertSame('*', $puts[1]->header('If-None-Match')[0]);
        $this->assertSame('"e1"', $puts[2]->header('If-Match')[0]);
        $this->assertCount(1, $this->store);
        $this->assertSame(1, CalDavEvent::query()->count());
        $this->assertSame('"e2"', CalDavEvent::query()->firstOrFail()->etag);
        $this->assertNull($entry->account->fresh()->write_error);

        // Nothing left to do: no further write.
        $this->assertSame(0, Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]));
        $this->assertCount(3, $this->requests('PUT'));
        $this->assertCount(0, $this->requests('DELETE'));
    }

    public function test_a_uid_conflict_at_another_address_is_resolved_with_the_address_the_server_names(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();
        $existing = '/123456/calendars/home/other-name.ics';
        $this->store[$existing] = ['body' => 'old', 'etag' => '"x1"'];
        $this->before = function (Request $request, string $method, string $path) use ($existing) {
            if ($method === 'PUT' && $request->hasHeader('If-None-Match')) {
                return Http::response('<?xml version="1.0"?><D:error xmlns:D="DAV:" xmlns:C="urn:ietf:params:xml:ns:caldav"><C:no-uid-conflict><D:href>'.$existing.'</D:href></C:no-uid-conflict></D:error>', 403);
            }

            return null;
        };

        $booking = $this->book();

        $this->assertStringContainsString('UID:booking-'.$booking->external_id, $this->store[$existing]['body']);
        $this->assertCount(1, $this->store);
        $this->assertStringEndsWith('other-name.ics', CalDavEvent::query()->firstOrFail()->href);
    }

    public function test_an_event_the_host_deleted_on_the_server_is_not_put_back(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->type->update(['requires_confirmation' => true]);
        $this->server();

        $booking = $this->book();
        $this->store = [];
        app(BookingService::class)->confirm($booking);

        // One create and one change attempt that found nothing: no third request puts it back.
        $this->assertCount(2, $this->requests('PUT'));
        $this->assertSame([], $this->store);
        $this->assertSame(0, Booking::query()->where('status', Booking::STATUS_REQUESTED)->count());
        $this->assertCount(1, CalDavEvent::query()->get());
        $this->assertSame(0, Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]));
        $this->assertCount(2, $this->requests('PUT'));
    }

    public function test_a_server_that_refuses_the_write_does_not_break_the_booking(): void
    {
        $entry = $this->caldav(['read_busy' => false]);
        $this->server();
        $this->before = fn (Request $request, string $method) => $method === 'PUT' ? Http::response('secret body '.self::PASSWORD, 403) : null;

        $booking = $this->book();

        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status);
        $error = (string) $entry->account->fresh()->write_error;
        $this->assertNotSame('', $error);
        $this->assertStringNotContainsString('secret body', $error);
        $this->assertStringNotContainsString(self::PASSWORD, $error.implode("\n", $this->logged));
        $this->assertSame(CalDavConnection::STATUS_CONNECTED, $entry->account->fresh()->status);
    }

    public function test_a_refused_login_while_writing_marks_the_account_and_the_job_asks_the_queue_to_stop(): void
    {
        $entry = $this->caldav(['read_busy' => false, 'is_target' => false]);
        $booking = $this->book();
        CalDavCalendarEntry::query()->update(['is_target' => true]);
        Http::fake(['*' => Http::response('', 401)]);

        (new SyncCalDavEvent($booking->external_id))->handle(app(CalDavEventSync::class));

        $this->assertSame(CalDavConnection::STATUS_REAUTH, $entry->account->fresh()->status);
        $this->assertNotNull($entry->account->fresh()->write_error);
        Http::assertSentCount(1);
    }

    // ---------------------------------------------------------------- Review lessons (Microsoft fixes carried over)

    private const CAL2 = 'https://p12-caldav.icloud.com/123456/calendars/other/home/';

    private function secondCalDav(): CalDavCalendarEntry
    {
        return $this->caldav(['is_target' => false, 'read_busy' => false, 'url' => self::CAL2], ['username' => 'other@icloud.com']);
    }

    /** @return int How many log lines carry the text. */
    private function loggedCount(string $text): int
    {
        return count(array_filter($this->logged, fn (string $line) => str_contains($line, $text)));
    }

    public function test_pruning_forgets_the_caldav_links_but_leaves_the_event_on_the_server(): void
    {
        config(['statamic-booking.keep_days' => 30]);
        $this->caldav(['read_busy' => false]);
        $this->server();
        $old = Booking::create([
            'endpoint' => 'beratung', 'external_id' => 'alt-1', 'status' => Booking::STATUS_BOOKED,
            'scheduled_at' => now()->subDays(40), 'name' => 'Maria', 'email' => 'guest@example.com',
        ]);
        $keep = $this->book();
        $this->assertSame(1, CalDavEvent::query()->count());
        CalDavEvent::create(['booking_external_id' => $old->external_id, 'caldav_id' => CalDavConnection::query()->value('id'), 'calendar_url' => self::CAL, 'uid' => 'u', 'href' => self::CAL.'booking-alt-1.ics', 'state_hash' => 'x']);

        Artisan::call('statamic:booking:prune');

        $this->assertSame([$keep->external_id], CalDavEvent::query()->pluck('booking_external_id')->all());
        $this->assertCount(0, $this->requests('DELETE'));
        $this->assertCount(1, $this->store);
    }

    public function test_moving_the_target_from_an_account_that_needs_a_new_password_still_writes_the_new_event(): void
    {
        $first = $this->caldav(['read_busy' => false]);
        $second = $this->secondCalDav();
        $this->server();
        $booking = $this->book();
        $this->assertCount(1, $this->store);

        $this->before = fn (Request $request, string $method) => $method === 'DELETE' ? Http::response('', 401) : null;
        $first->update(['is_target' => false]);
        $second->update(['is_target' => true]);

        (new SyncCalDavEvent($booking->external_id))->handle(app(CalDavEventSync::class));

        $mapping = CalDavEvent::query()->firstOrFail();
        $this->assertSame(self::CAL2, $mapping->calendar_url);
        $this->assertSame($second->caldav_id, $mapping->caldav_id);
        $this->assertArrayHasKey('/123456/calendars/other/home/booking-'.$booking->external_id.'.ics', $this->store);
        $this->assertSame(CalDavConnection::STATUS_REAUTH, $first->account->fresh()->status);
        $this->assertNull($second->account->fresh()->write_error);
    }

    public function test_cleanup_at_an_old_caldav_account_that_lost_its_rights_is_dropped_once_with_a_warning(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->google(false);
        $this->server();
        $booking = $this->book();
        $this->before = fn (Request $request, string $method) => $method === 'DELETE' ? Http::response('', 403) : null;

        app(CalDavEventSync::class)->removePrevious($booking->external_id);

        $this->assertSame(0, CalDavEvent::query()->count());
        $this->assertSame(1, $this->loggedCount('an old CalDAV event could not be removed'));
        $this->assertCount(1, $this->requests('DELETE'));

        app(CalDavEventSync::class)->removePrevious($booking->external_id);
        $this->assertCount(1, $this->requests('DELETE'));
        $this->assertSame(1, $this->loggedCount('an old CalDAV event could not be removed'));
    }

    public function test_cleanup_at_an_old_account_with_a_temporary_failure_is_retried(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();
        $booking = $this->book();
        $this->before = fn (Request $request, string $method) => $method === 'DELETE' ? Http::response('', 503) : null;

        try {
            app(CalDavEventSync::class)->removePrevious($booking->external_id);
            $this->fail('A temporary failure must be thrown so the queue retries.');
        } catch (CalDavException $e) {
            $this->assertSame(503, $e->status);
        }

        $this->assertSame(1, CalDavEvent::query()->count());
    }

    public function test_an_empty_calendar_list_keeps_calendars_target_and_ticks(): void
    {
        $entry = $this->caldav();
        $this->before = fn (Request $request, string $method, string $path) => $method === 'PROPFIND' && $path === '/123456/calendars/'
            ? $this->xml($this->multistatus(''))
            : null;
        $this->server();

        $this->assertFalse(app(CalDavSync::class)->refreshCalendars($entry->account));

        $this->assertTrue($entry->fresh()->is_target);
        $this->assertTrue($entry->fresh()->read_busy);
        $this->assertNotNull($entry->account->fresh()->last_error);
    }

    public function test_a_target_the_server_no_longer_lists_is_kept_and_reported(): void
    {
        $target = $this->caldav();
        $other = CalDavCalendarEntry::create([
            'caldav_id' => $target->caldav_id, 'url' => self::HOME.'gone/', 'summary' => 'Alt', 'writable' => true,
        ]);

        app(CalDavSync::class)->storeCalendars($target->account, [['url' => self::HOME.'work/', 'summary' => 'Arbeit', 'writable' => false]]);

        $this->assertNotNull($target->fresh());
        $this->assertTrue($target->fresh()->is_target);
        $this->assertNotNull($target->fresh()->last_error);
        $this->assertNotNull($target->account->fresh()->write_error);
        $this->assertNull($other->fresh());
    }

    public function test_a_calendar_address_that_does_not_fit_the_column_is_skipped_with_a_warning(): void
    {
        $entry = $this->caldav();
        $long = self::HOME.str_repeat('a', 600).'/';

        app(CalDavSync::class)->storeCalendars($entry->account, [
            ['url' => self::CAL, 'summary' => 'Privat', 'writable' => true],
            ['url' => $long, 'summary' => str_repeat('s', 400), 'writable' => true],
        ]);

        $this->assertSame(1, CalDavCalendarEntry::query()->count());
        $this->assertTrue($entry->fresh()->is_target);
        $this->assertNotEmpty(array_filter($this->logged, fn (string $line) => str_contains($line, 'CalDAV calendar address too long')));
        $this->assertSame([], array_filter($this->logged, fn (string $line) => str_contains($line, self::PASSWORD)));
    }

    public function test_the_own_event_is_recognised_by_its_parsed_uid_even_when_the_line_is_folded(): void
    {
        $entry = $this->caldav(['fetched_at' => null, 'busy' => null]);
        $folded = "BEGIN:VEVENT\r\nUID:booking-own-booking@\r\n localhost\r\nDTSTAMP:20261201T000000Z\r\nDTSTART:20261208T100000Z\r\nDTEND:20261208T103000Z\r\nEND:VEVENT\r\n";
        $this->report = [$this->ics($folded.$this->vevent('foreign', "DTSTART:20261208T110000Z\r\nDTEND:20261208T113000Z"))];
        $this->server();

        $busy = app(CalDavClient::class)->busy(
            $entry->account, self::CAL, CarbonImmutable::parse('2026-12-07T00:00:00Z'), CarbonImmutable::parse('2026-12-10T00:00:00Z'),
            ['booking-own-booking@localhost' => true],
        );

        $this->assertSame([['2026-12-08T11:00:00+00:00', '2026-12-08T11:30:00+00:00']], $busy);
    }

    public function test_an_event_deleted_on_the_server_while_a_changed_state_is_written_is_not_put_back(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->type->update(['requires_confirmation' => true]);
        $this->server();
        $booking = $this->book();
        $account = CalDavConnection::query()->firstOrFail();

        $this->before = function (Request $request, string $method, string $path) {
            if ($method === 'PUT' && $request->hasHeader('If-Match')) {
                return Http::response('', 412);
            }

            return $method === 'PROPFIND' && str_contains($path, '/home/booking-') ? Http::response('', 404) : null;
        };
        app(BookingService::class)->confirm($booking);

        $this->assertNull($account->fresh()->write_error);
        $this->assertCount(1, CalDavEvent::query()->get());
    }

    public function test_marking_an_account_for_a_new_password_moves_its_updated_at_for_the_alert_time(): void
    {
        $entry = $this->caldav(['read_busy' => false]);
        $booking = $this->book();
        $before = $entry->account->fresh()->updated_at;
        $this->travelTo(CarbonImmutable::parse('2026-12-07T09:00:00Z'));
        Http::fake(['*' => Http::response('', 401)]);

        (new SyncCalDavEvent($booking->external_id))->handle(app(CalDavEventSync::class));

        $account = $entry->account->fresh();
        $this->assertSame(CalDavConnection::STATUS_REAUTH, $account->status);
        $this->assertTrue($account->updated_at->greaterThan($before));
        $this->assertEquals(CarbonImmutable::parse('2026-12-07T09:00:00Z')->getTimestamp(), $account->updated_at->getTimestamp());
    }

    public function test_a_cancellation_after_a_lost_first_answer_still_removes_the_event_from_the_server(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();
        $lost = true;
        $this->before = function (Request $request, string $method, string $path) use (&$lost) {
            if ($method === 'PUT' && $lost) {
                $lost = false;
                $this->store[$path] = ['body' => $request->body(), 'etag' => '"e'.++$this->etags.'"'];

                return Http::response('', 503);
            }

            return null;
        };

        $booking = $this->book();
        $this->assertCount(1, $this->store);
        // The link is there even though no answer came, with no confirmed state.
        $this->assertSame('', CalDavEvent::query()->firstOrFail()->state_hash);

        app(BookingService::class)->cancelByHost($booking->fresh());

        $this->assertSame([], $this->store);
        $this->assertSame(0, CalDavEvent::query()->count());
    }

    public function test_a_retry_after_an_existing_event_was_found_keeps_its_state_even_when_the_second_write_is_refused(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();
        $lost = true;
        $refuse = false;
        $this->before = function (Request $request, string $method, string $path) use (&$lost, &$refuse) {
            if ($method === 'PUT' && $lost) {
                $lost = false;
                $this->store[$path] = ['body' => $request->body(), 'etag' => '"e'.++$this->etags.'"'];

                return Http::response('', 503);
            }
            if ($method === 'PUT' && $refuse && $request->hasHeader('If-Match')) {
                return Http::response('', 403);
            }

            return null;
        };
        $booking = $this->book();
        $refuse = true;

        Artisan::call('statamic:booking:caldav', ['--skip-calendar-list' => true]);

        // The 412 on create showed the event; the refused update must not forget it.
        $mapping = CalDavEvent::query()->firstOrFail();
        $this->assertSame('"e1"', $mapping->etag);
        $this->assertSame('', $mapping->state_hash);

        $refuse = false;
        app(BookingService::class)->cancelByHost($booking->fresh());
        $this->assertSame([], $this->store);
        $this->assertSame(0, CalDavEvent::query()->count());
    }

    public function test_a_definitive_rejection_of_the_first_attempt_leaves_no_link_behind(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();
        $this->before = fn (Request $request, string $method) => $method === 'PUT' ? Http::response('', 403) : null;

        $this->book();

        $this->assertSame(0, CalDavEvent::query()->count());
    }

    public function test_the_guest_address_is_left_out_of_the_description_unless_it_is_allowed(): void
    {
        $this->caldav(['read_busy' => false]);
        $this->server();

        $this->book();
        $this->assertStringContainsString('Guest: Maria', str_replace("\r\n ", '', $this->requests('PUT')[0]->body()));
        $this->assertStringNotContainsString('guest@example.com', $this->requests('PUT')[0]->body());

        config(['statamic-booking.native.caldav.include_guest_email' => true]);
        $this->book('2026-12-08T11:00:00Z');
        $this->assertStringContainsString('guest@example.com', str_replace("\r\n ", '', $this->requests('PUT')[1]->body()));
    }

    public function test_google_and_microsoft_keep_the_address_by_default_and_can_drop_it(): void
    {
        $booking = $this->book();
        $details = new BookingEventDetails;

        $this->assertStringContainsString('guest@example.com', $details->forBooking($booking, false, 'google')['description']);
        $this->assertStringContainsString('guest@example.com', $details->forBooking($booking, false, 'microsoft')['description']);

        config(['statamic-booking.native.google.include_guest_email' => false, 'statamic-booking.native.microsoft.include_guest_email' => false]);
        $this->assertStringNotContainsString('guest@example.com', $details->forBooking($booking, false, 'google')['description']);
        $this->assertStringNotContainsString('guest@example.com', $details->forBooking($booking, false, 'microsoft')['description']);
        $this->assertStringContainsString('Maria', $details->forBooking($booking, false, 'google')['description']);
    }

    public function test_the_password_is_never_in_the_account_json_the_error_the_log_or_the_page(): void
    {
        $entry = $this->caldav(['read_busy' => false]);
        $this->server();
        $this->before = fn (Request $request, string $method) => $method === 'PUT' ? Http::response('boom '.self::PASSWORD, 500) : null;

        $this->book();

        $account = $entry->account->fresh();
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($account));
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode($account->toArray()));
        $this->assertStringNotContainsString(self::PASSWORD, (string) $account->write_error.(string) $account->last_error.implode("\n", $this->logged));
    }

    // ---------------------------------------------------------------- One target for all providers

    public function test_there_is_exactly_one_target_across_google_microsoft_and_caldav(): void
    {
        $this->signIn('manage booking setup');
        $google = $this->google();
        $microsoft = $this->microsoft(false);
        $entry = $this->caldav(['is_target' => false, 'read_busy' => false]);
        Http::fake(['*' => Http::response('', 404)]);
        $this->assertSame('google', TargetCalendar::current()['provider']);

        $this->patch('/cp/booking/caldav', ['read' => [], 'target' => $entry->id])->assertSessionHas('success');
        $this->assertSame('caldav', TargetCalendar::current()['provider']);
        $this->assertFalse($google->fresh()->is_target);
        $this->assertFalse($microsoft->fresh()->is_target);
        $this->assertSame(1, GoogleCalendarEntry::query()->where('is_target', true)->count()
            + MicrosoftCalendarEntry::query()->where('is_target', true)->count()
            + CalDavCalendarEntry::query()->where('is_target', true)->count());

        $this->patch('/cp/booking/microsoft', ['read' => [], 'target' => $microsoft->id])->assertSessionHas('success');
        $this->assertSame('microsoft', TargetCalendar::current()['provider']);
        $this->assertFalse($entry->fresh()->is_target);

        $this->get('/cp/booking/caldav')->assertOk()->assertInertia(fn ($page) => $page
            ->where('currentTarget.provider', 'microsoft'));

        // "No target" on the CalDAV page keeps a target of another provider.
        $this->patch('/cp/booking/caldav', ['read' => [], 'target' => null])->assertSessionHas('success');
        $this->assertSame('microsoft', TargetCalendar::current()['provider']);

        $this->patch('/cp/booking/caldav', ['read' => [], 'target' => $entry->id])->assertSessionHas('success');
        $this->assertSame('caldav', TargetCalendar::current()['provider']);
        $this->assertFalse($microsoft->fresh()->is_target);
    }

    public function test_moving_the_target_writes_to_the_new_provider_and_cleans_up_the_old_one(): void
    {
        $this->signIn('manage booking setup');
        $google = $this->google();
        $entry = $this->caldav(['is_target' => false, 'read_busy' => false]);
        $this->server();
        $this->before = fn (Request $request) => str_contains($request->url(), 'googleapis.com') ? Http::response(['id' => 'google-event']) : null;

        $booking = $this->book();
        $this->assertCount(1, $this->requests('POST', 'googleapis.com'));

        $this->patch('/cp/booking/caldav', ['read' => [], 'target' => $entry->id])->assertSessionHas('success');

        $this->assertFalse($google->fresh()->is_target);
        $this->assertSame([$booking->external_id], CalDavEvent::query()->pluck('booking_external_id')->all());
        $this->assertCount(1, $this->store);
        $this->assertCount(1, $this->requests('DELETE', 'googleapis.com'));
    }

    public function test_a_read_only_calendar_cannot_be_the_target(): void
    {
        $this->signIn('manage booking setup');
        $entry = $this->caldav();
        $readOnly = CalDavCalendarEntry::create(['caldav_id' => $entry->caldav_id, 'url' => self::HOME.'work/', 'summary' => 'Arbeit', 'writable' => false]);

        $this->patch('/cp/booking/caldav', ['read' => [], 'target' => $readOnly->id])->assertSessionHas('error');

        $this->assertTrue($entry->fresh()->is_target);
        $this->assertFalse($readOnly->fresh()->is_target);
    }

    // ---------------------------------------------------------------- Control Panel

    public function test_the_page_renders_without_any_secret_and_actions_need_the_setup_permission(): void
    {
        $entry = $this->caldav();
        $this->signIn('access bookings utility', 'manage bookings');
        $path = '/cp/booking/caldav';
        $this->getJson($path)->assertForbidden();
        $this->postJson($path, ['server_url' => self::SERVER, 'username' => 'a', 'password' => 'b'])->assertForbidden();
        $this->patchJson($path, ['read' => [], 'target' => null])->assertForbidden();
        $this->postJson($path.'/resync')->assertForbidden();
        $this->postJson($path.'/'.$entry->caldav_id.'/calendars/refresh')->assertForbidden();
        $this->deleteJson($path.'/'.$entry->caldav_id)->assertForbidden();
        Http::assertNothingSent();

        $this->signIn('manage booking setup');
        $response = $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
            ->component('statamic-booking::CalDav/Index')
            ->has('accounts', 1)
            ->where('accounts.0.username', self::USER)
            ->where('accounts.0.calendars.0.summary', 'Privat')
            ->where('accounts.0.calendars.0.isTarget', true)
            ->has('presets', 4)
            ->where('urls.store', cp_route('booking.caldav.store')));
        $this->assertStringNotContainsString(self::PASSWORD, $response->getContent());
        $this->assertStringNotContainsString(base64_encode(self::PASSWORD), $response->getContent());
    }

    public function test_reloading_the_list_and_disconnecting_keep_the_events_on_the_server(): void
    {
        $this->signIn('manage booking setup');
        $entry = $this->caldav(['read_busy' => false]);
        $this->server();
        $this->book();
        $this->assertCount(1, $this->store);

        $this->post('/cp/booking/caldav/'.$entry->caldav_id.'/calendars/refresh')->assertSessionHas('success');
        // The list is the server's now: "Privat" and the read-only "Arbeit"; the target stays.
        $this->assertSame(['Arbeit', 'Privat'], CalDavCalendarEntry::query()->orderBy('summary')->pluck('summary')->all());
        $this->assertTrue($entry->fresh()->is_target);

        $this->delete('/cp/booking/caldav/'.$entry->caldav_id)->assertRedirect(cp_route('booking.caldav.index'));
        $this->assertSame(0, CalDavConnection::query()->count());
        $this->assertSame(0, CalDavCalendarEntry::query()->count());
        $this->assertSame(0, CalDavEvent::query()->count());
        $this->assertCount(1, $this->store);
        $this->assertCount(0, $this->requests('DELETE'));
    }

    public function test_the_password_can_be_replaced_for_the_same_server_and_user(): void
    {
        $this->signIn('manage booking setup');
        $entry = $this->caldav();
        $entry->account->update(['status' => CalDavConnection::STATUS_REAUTH]);
        $this->server();

        $this->post('/cp/booking/caldav', ['server_url' => self::SERVER, 'username' => self::USER, 'password' => 'new-app-password'])
            ->assertSessionHas('success');

        $this->assertSame(1, CalDavConnection::query()->count());
        $account = CalDavConnection::query()->firstOrFail();
        $this->assertSame('new-app-password', $account->password);
        $this->assertSame(CalDavConnection::STATUS_CONNECTED, $account->status);
        $this->assertSame($entry->id, CalDavCalendarEntry::query()->where('url', self::CAL)->firstOrFail()->id);
    }

    public function test_the_scheduled_command_is_registered_and_does_nothing_without_accounts(): void
    {
        Http::fake();

        $this->assertSame(0, Artisan::call('statamic:booking:caldav'));

        Http::assertNothingSent();
        $this->assertTrue(collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->contains(fn ($event) => str_contains((string) $event->command, 'statamic:booking:caldav')));
    }

    public function test_connecting_and_resyncing_work_before_the_catch_up_column_is_migrated(): void
    {
        // The DDL first: on MySQL it commits, the next test starts from a fresh schema again.
        Schema::table((new CalDavConnection)->getTable(), fn (Blueprint $table) => $table->dropColumn('catch_up_since'));
        $this->restartTransaction();
        $this->schemaWasChanged();
        $this->signIn('manage booking setup');
        $this->server();

        $this->post('/cp/booking/caldav', [
            'label' => 'Mein iCloud', 'server_url' => self::SERVER, 'username' => self::USER, 'password' => self::PASSWORD,
        ])->assertRedirect(cp_route('booking.caldav.index'))->assertSessionHas('success')->assertSessionMissing('error');
        $this->assertSame(1, CalDavConnection::accounts()->count());

        $this->post(cp_route('booking.caldav.resync'))->assertRedirect()->assertSessionMissing('error');
        $this->get('/cp/booking/caldav')->assertOk();
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use DOMElement;
use Exception;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Native\Feeds\HostGuard;
use Goldnead\StatamicBooking\Native\Feeds\IcsBusy;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LengthException;
use RuntimeException;

/**
 * CalDAV over Laravel's `Http`, no CalDAV library. Every method, header and property below comes from the
 * specifications (read on 2026-12-09), the URL stands at the place it is used:
 *
 * - CalDAV, RFC 4791: https://www.rfc-editor.org/rfc/rfc4791
 *   calendar-home-set (6.2.1), supported-calendar-component-set (5.2.3), calendar-query REPORT with
 *   comp-filter and time-range (7.8, 9.7, 9.9), calendar object resources and their PUT rules (5.3.2,
 *   5.3.4: `If-None-Match: *` creates, `If-Match: <etag>` changes, the ETag of the answer may be missing
 *   when the server stored something else than was sent), `no-uid-conflict` (5.3.2.1).
 * - WebDAV, RFC 4918: https://www.rfc-editor.org/rfc/rfc4918 (PROPFIND with `Depth`, 207 Multi-Status).
 * - Current user principal, RFC 5397: https://www.rfc-editor.org/rfc/rfc5397
 * - Access control, RFC 3744: https://www.rfc-editor.org/rfc/rfc3744 (`current-user-privilege-set`, 5.4).
 *   RFC 4791 section 3 makes WebDAV ACL a MUST for CalDAV servers.
 * - Conditional requests, RFC 7232: https://www.rfc-editor.org/rfc/rfc7232 (412 when a condition fails).
 * - Basic authentication, RFC 7617: https://www.rfc-editor.org/rfc/rfc7617 (over TLS only: see {@see HostGuard}).
 * - Well-known URI for CalDAV, RFC 6764 section 6: https://www.rfc-editor.org/rfc/rfc6764#section-6
 * - Collection tag: https://github.com/apple/ccs-calendarserver/blob/master/doc/Extensions/caldav-ctag.txt
 *   (marked deprecated there; servers may answer it with the WebDAV sync token, RFC 6578, which is
 *   asked for as the second choice).
 * - iCloud app-specific passwords: https://support.apple.com/en-us/102654
 *
 * The credentials are only ever sent to the server the host entered (host and port), to iCloud's
 * `pNN-caldav.icloud.com` and to hosts named in `native.caldav.allowed_hosts`, and only after {@see HostGuard} accepted the address (SSRF).
 * Error messages are fixed text plus the HTTP status: never the server's answer, never the password.
 */
class CalDavClient
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    private const REDIRECTS = [301, 302, 307, 308];

    public function __construct(private readonly HostGuard $guard, private readonly IcsBusy $ics) {}

    /**
     * Find the calendar home of the account: current-user-principal (RFC 5397), then calendar-home-set
     * (RFC 4791 6.2.1); when the entered address does not answer, the well-known address (RFC 6764).
     *
     * @return array{principal: string|null, home: string}
     */
    public function discover(CalDavConnection $account): array
    {
        // The entered address must pass the checks itself (no login in the URL, https, public) before any
        // fallback address on the same host is tried.
        $this->pin($account->server_url);

        $last = null;
        $port = parse_url($account->server_url, PHP_URL_PORT);
        $origin = (string) parse_url($account->server_url, PHP_URL_SCHEME).'://'.(string) parse_url($account->server_url, PHP_URL_HOST).($port === null ? '' : ':'.$port);

        foreach ([$account->server_url, $origin.'/.well-known/caldav'] as $start) {
            try {
                [$principal, $home] = $this->locate($account, $start);
                if ($home !== null) {
                    return ['principal' => $principal, 'home' => $home];
                }
            } catch (CalDavReauthRequired $e) {
                throw $e;
            } catch (CalDavException $e) {
                $last = $e;
            }
        }

        throw $last ?? new CalDavException(__('statamic-booking::cp.caldav_no_home'));
    }

    /**
     * The event calendars of the account.
     *
     * @return list<array{url: string, summary: string|null, writable: bool}>
     */
    public function listCalendars(CalDavConnection $account): array
    {
        $home = $account->home_url;
        if ($home === null || $home === '') {
            $found = $this->discover($account);
            $account->forceFill(['principal_url' => $found['principal'], 'home_url' => $found['home']]);
            $home = $found['home'];
            if ($account->exists) {
                $account->save();
            }
        }

        $props = '<d:resourcetype/><d:displayname/><c:supported-calendar-component-set/><d:current-user-privilege-set/>';
        try {
            $entries = $this->propfind($account, $home, 1, $props, $final);
        } catch (CalDavException $e) {
            // The home moved (the server was reorganised): ask again once.
            if ($e->status !== 404 || ! $account->exists) {
                throw $e;
            }

            $found = $this->discover($account);
            $account->forceFill(['principal_url' => $found['principal'], 'home_url' => $found['home']])->save();
            $entries = $this->propfind($account, $found['home'], 1, $props, $final);
        }

        $calendars = [];
        foreach ($entries as $entry) {
            $type = $entry['props']['{'.CalDavXml::DAV.'}resourcetype'] ?? null;
            if ($type === null || CalDavXml::children($type, CalDavXml::CALDAV, 'calendar') === []) {
                continue;
            }

            // Without the property every component type is allowed (RFC 4791 5.2.3).
            $components = $entry['props']['{'.CalDavXml::CALDAV.'}supported-calendar-component-set'] ?? null;
            if ($components !== null && ! $this->supportsEvents($components)) {
                continue;
            }

            $calendars[$entry['href']] = [
                'url' => $entry['href'],
                'summary' => CalDavXml::text($entry['props']['{'.CalDavXml::DAV.'}displayname'] ?? null),
                'writable' => $this->writable($entry['props']['{'.CalDavXml::DAV.'}current-user-privilege-set'] ?? null),
            ];
        }

        return array_values($calendars);
    }

    /** The collection tag (or sync token) that changes whenever something in the calendar changes. */
    public function ctag(CalDavConnection $account, string $calendarUrl): ?string
    {
        $entries = $this->propfind($account, $calendarUrl, 0, '<cs:getctag/><d:sync-token/>');
        $props = $entries[0]['props'] ?? [];

        return CalDavXml::text($props['{'.CalDavXml::CS.'}getctag'] ?? null)
            ?? CalDavXml::text($props['{'.CalDavXml::DAV.'}sync-token'] ?? null);
    }

    /**
     * The busy times of one calendar. REPORT calendar-query with a time-range (RFC 4791 7.8 and 9.9): the
     * server sends every event that touches the range, series as one resource with its RRULE. They are not
     * expanded by the server, but here, with the same code as for a calendar subscription.
     *
     * @param  array<string, true>  $ownUids  Events the addon wrote itself: they never close their own slot.
     * @return list<array{string, string}> UTC start and end pairs (ISO 8601).
     */
    public function busy(CalDavConnection $account, string $calendarUrl, CarbonImmutable $from, CarbonImmutable $to, array $ownUids = []): array
    {
        $range = 'start="'.$from->utc()->format('Ymd\THis\Z').'" end="'.$to->utc()->format('Ymd\THis\Z').'"';
        $body = '<?xml version="1.0" encoding="utf-8"?>'
            .'<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            .'<d:prop><d:getetag/><c:calendar-data/></d:prop>'
            .'<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range '.$range.'/></c:comp-filter></c:comp-filter></c:filter>'
            .'</c:calendar-query>';

        $response = $this->check($account, $this->send($account, 'REPORT', $calendarUrl, $body, ['Depth' => '1']), reauthOnForbidden: true);
        $entries = $this->multistatus($response);

        $spans = [];
        $read = 0;
        $dropped = 0;
        foreach ($entries as $entry) {
            $data = CalDavXml::text($entry['props']['{'.CalDavXml::CALDAV.'}calendar-data'] ?? null);
            if ($data === null) {
                continue;
            }

            try {
                // The UIDs come from the parsed VEVENTs (folded lines, parameters), not from the raw text.
                [$resource, $resourceRead, $resourceDropped] = $this->ics->parse($data, $from, $to, $ownUids);
            } catch (Exception) {
                // A resource that cannot be read. An `Error` (a missing class, a type error) is a bug of ours, not of the
                // server's data: it passes through and is reported, it must not pass for "none of the events could be read".
                $read++;
                $dropped++;

                continue;
            }

            $read += $resourceRead;
            $dropped += $resourceDropped;
            array_push($spans, ...$resource);
        }

        if ($read > 0 && $dropped >= $read) {
            // Nothing usable is left: the old data must not pass for a fresh, empty calendar.
            throw new CalDavException(__('statamic-booking::cp.caldav_invalid_events'));
        }

        return IcsBusy::merge($spans);
    }

    /** The ETag of a calendar object resource (RFC 4918 getetag), or a 404 {@see CalDavException} when it is gone. */
    public function etag(CalDavConnection $account, string $url): ?string
    {
        $entries = $this->propfind($account, $url, 0, '<d:getetag/>');

        return CalDavXml::text($entries[0]['props']['{'.CalDavXml::DAV.'}getetag'] ?? null);
    }

    /**
     * PUT a calendar object resource (RFC 4791 5.3.2 / 5.3.4). New: `If-None-Match: *`; changed: `If-Match`.
     * The answers a caller reacts to (409, 412, 403, 404) are returned, everything else unusual is thrown.
     */
    public function put(CalDavConnection $account, string $url, string $ics, ?string $etag): Response
    {
        $headers = $etag === null ? ['If-None-Match' => '*'] : ['If-Match' => $etag];

        return $this->check($account, $this->send($account, 'PUT', $url, $ics, $headers, 'text/calendar; charset=utf-8'), accept: [403, 404, 409, 412]);
    }

    public function delete(CalDavConnection $account, string $url, ?string $etag): Response
    {
        return $this->check($account, $this->send($account, 'DELETE', $url, null, $etag === null ? [] : ['If-Match' => $etag]), accept: [404, 410, 412]);
    }

    /**
     * The `DAV:href` a server names in a `no-uid-conflict` precondition failure (RFC 4791 5.3.2.1).
     */
    public function conflictHref(Response $response, string $base): ?string
    {
        if (! str_contains($response->body(), 'no-uid-conflict')
            || preg_match('~<(?:[A-Za-z0-9]+:)?href[^>]*>\s*([^<\s]+)\s*</~i', $response->body(), $match) !== 1) {
            return null;
        }

        return $this->resolve($base, $match[1]);
    }

    /** @return array{0: string|null, 1: string|null} Principal and calendar home. */
    private function locate(CalDavConnection $account, string $start): array
    {
        $entries = $this->propfind($account, $start, 0, '<d:current-user-principal/><c:calendar-home-set/>', $final);
        $props = $entries[0]['props'] ?? [];
        $principal = CalDavXml::hrefs($props['{'.CalDavXml::DAV.'}current-user-principal'] ?? null)[0] ?? null;
        $principal = $principal === null ? null : $this->resolve($final ?? $start, $principal);
        $home = CalDavXml::hrefs($props['{'.CalDavXml::CALDAV.'}calendar-home-set'] ?? null)[0] ?? null;
        $home = $home === null ? null : $this->resolve($final ?? $start, $home);

        if ($home === null && $principal !== null) {
            $entries = $this->propfind($account, $principal, 0, '<c:calendar-home-set/>', $final);
            $home = CalDavXml::hrefs($entries[0]['props']['{'.CalDavXml::CALDAV.'}calendar-home-set'] ?? null)[0] ?? null;
            $home = $home === null ? null : $this->resolve($final ?? $principal, $home);
        }

        return [$principal, $home];
    }

    private function supportsEvents(DOMElement $components): bool
    {
        foreach (CalDavXml::children($components, CalDavXml::CALDAV, 'comp') as $comp) {
            if (strcasecmp($comp->getAttribute('name'), 'VEVENT') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user may add and remove events (RFC 3744 5.4). `write` aggregates the writing rights;
     * a server that lists them single needs write-content, bind and unbind. Without the property nothing is claimed.
     */
    private function writable(?DOMElement $set): bool
    {
        if ($set === null) {
            return false;
        }

        $granted = [];
        foreach (CalDavXml::children($set, CalDavXml::DAV, 'privilege') as $privilege) {
            foreach ($privilege->childNodes as $name) {
                if ($name instanceof DOMElement && $name->namespaceURI === CalDavXml::DAV) {
                    $granted[$name->localName] = true;
                }
            }
        }

        return isset($granted['all']) || isset($granted['write'])
            || (isset($granted['write-content']) && isset($granted['bind']) && isset($granted['unbind']));
    }

    /**
     * @param  string|null  $final  Receives the address that finally answered (after redirects).
     * @return list<array{href: string, props: array<string, DOMElement>}>
     */
    private function propfind(CalDavConnection $account, string $url, int $depth, string $props, ?string &$final = null): array
    {
        $body = '<?xml version="1.0" encoding="utf-8"?>'
            .'<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:cs="http://calendarserver.org/ns/">'
            .'<d:prop>'.$props.'</d:prop></d:propfind>';

        $response = $this->check($account, $this->send($account, 'PROPFIND', $url, $body, ['Depth' => (string) $depth], finalUrl: $final), reauthOnForbidden: true);
        $entries = $this->multistatus($response);
        $base = $final ?? $url;

        return array_map(fn (array $entry) => ['href' => $this->resolve($base, $entry['href'])] + $entry, $entries);
    }

    /** @return list<array{href: string, props: array<string, DOMElement>}> */
    private function multistatus(Response $response): array
    {
        // One message for "nothing there" and "something else answers": the difference would let the form
        // probe which service listens at an address. The detail is only in the log (no address, no login).
        if ($response->status() !== 207) {
            Log::info('CalDAV answer is not a multistatus.', ['status' => $response->status()]);

            throw new CalDavException(__('statamic-booking::cp.caldav_unreachable'), status: $response->status());
        }

        try {
            return CalDavXml::multistatus($response->body());
        } catch (RuntimeException $e) {
            Log::info('CalDAV multistatus could not be read.', ['status' => $response->status(), 'reason' => $e->getMessage()]);

            throw new CalDavException(__('statamic-booking::cp.caldav_unreachable'), status: $response->status());
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(CalDavConnection $account, string $method, string $url, ?string $body = null, array $headers = [], string $contentType = 'application/xml; charset=utf-8', ?string &$finalUrl = null): Response
    {
        $redirects = 0;

        while (true) {
            $this->assertCredentialsMayGo($account, $url);
            $pin = $this->pin($url);

            try {
                $request = Http::withBasicAuth($account->username, (string) $account->password)
                    ->withHeaders($headers)->timeout($this->timeout())->withoutRedirecting()
                    ->setHandler(new CurlHandler)->withOptions([
                        'decode_content' => false,
                        'proxy' => '',
                        'curl' => [CURLOPT_RESOLVE => $pin],
                        'progress' => static function (float $size, float $received): void {
                            if (max($size, $received) > self::MAX_BYTES) {
                                throw new LengthException;
                            }
                        },
                    ]);
                if ($body !== null) {
                    $request = $request->withBody($body, $contentType);
                }

                $response = $request->send($method, $url);
            } catch (ConnectionException|LengthException) {
                // Never the exception text: it can carry the address.
                throw new CalDavException(__('statamic-booking::cp.caldav_unreachable'), retryable: true);
            }

            if (in_array($response->status(), self::REDIRECTS, true)) {
                $location = $response->header('Location');
                if ($redirects === 3 || $location === '') {
                    throw new CalDavException(__('statamic-booking::cp.caldav_invalid_redirect'), status: $response->status());
                }

                // 301/302 are followed with the same method and body, as WebDAV clients do for PROPFIND/PUT.
                $url = $this->resolve($url, $location);
                $redirects++;

                continue;
            }

            $finalUrl = $url;

            return $response;
        }
    }

    /**
     * @param  list<int>  $accept  Statuses the caller handles itself.
     */
    private function check(CalDavConnection $account, Response $response, bool $reauthOnForbidden = false, array $accept = []): Response
    {
        $status = $response->status();

        if ($status === 401 || ($status === 403 && $reauthOnForbidden)) {
            $this->markReauth($account);

            throw new CalDavReauthRequired($status);
        }

        if ($response->successful() || in_array($status, $accept, true)) {
            return $response;
        }

        $retryAfter = $response->header('Retry-After');
        throw new CalDavException(
            __('statamic-booking::cp.caldav_http_error', ['status' => $status]),
            retryable: $status === 408 || $status === 429 || $status >= 500,
            status: $status,
            retryAfter: ctype_digit($retryAfter) ? min((int) $retryAfter, 3600) : null,
        );
    }

    private function markReauth(CalDavConnection $account): void
    {
        if ($account->exists) {
            // The password stays: the host may only need to confirm it; the status tells the sync to stop trying.
            $account->forceFill(['status' => CalDavConnection::STATUS_REAUTH, 'last_error' => __('statamic-booking::cp.caldav_reauth_hint')])->save();
        }
    }

    /** @return list<string> */
    private function pin(string $url): array
    {
        $this->assertPortAllowed($url);
        $error = '';
        try {
            return $this->guard->pin($url, $error);
        } catch (RuntimeException) {
            // A name that does not resolve is a network problem, everything else is the address being refused.
            throw $error === 'Calendar host could not be resolved.'
                ? new CalDavException(__('statamic-booking::cp.caldav_unreachable'), retryable: true)
                : new CalDavException(__('statamic-booking::cp.caldav_host_refused'));
        }
    }

    /**
     * The login goes to the host and port the user entered and to the hosts listed in
     * `native.caldav.allowed_hosts`, nowhere else. No "same site" guess: shared suffixes (duckdns.org,
     * github.io, herokuapp.com) would make strangers' hosts count as the same. One fixed exception:
     * iCloud answers with `pNN-caldav.icloud.com` (one host per account) for `caldav.icloud.com`.
     */
    private function assertCredentialsMayGo(CalDavConnection $account, string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $base = strtolower((string) parse_url($account->server_url, PHP_URL_HOST));
        $listed = array_map('strtolower', (array) config('statamic-booking.native.caldav.allowed_hosts', []));

        $sameAuthority = $host !== '' && $this->authority($url) === $this->authority($account->server_url);
        $listedHost = $host !== '' && in_array($host, $listed, true);
        // The pattern is anchored and has no dot-wildcards: `p12-caldav.icloud.com.example.org` does not match.
        $icloud = $base === 'caldav.icloud.com' && preg_match('/^p\d+-caldav\.icloud\.com$/', $host) === 1;

        if ($sameAuthority || $listedHost || $icloud) {
            return;
        }

        throw new CalDavException(__('statamic-booking::cp.caldav_host_foreign'));
    }

    /** Host and port, the port always spelled out (https: 443), so `host` and `host:443` are the same place. */
    private function authority(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT);

        return $host.':'.($port ?? 443);
    }

    /** Only the ports of `native.caldav.allowed_ports` (default 443): no port scanner, no login to a side service. */
    private function assertPortAllowed(string $url): void
    {
        $port = (int) (parse_url($url, PHP_URL_PORT) ?? 443);
        $allowed = array_map('intval', (array) config('statamic-booking.native.caldav.allowed_ports', [443]));

        if (! in_array($port, $allowed, true)) {
            throw new CalDavException(__('statamic-booking::cp.caldav_host_refused'));
        }
    }

    private function resolve(string $base, string $href): string
    {
        return (string) UriResolver::resolve(new Uri($base), new Uri($href));
    }

    private function timeout(): int
    {
        return max(1, (int) config('statamic-booking.native.caldav.timeout_seconds', 10));
    }
}

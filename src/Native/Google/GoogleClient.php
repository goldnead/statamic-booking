<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Native\Conference\ConferenceBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The Google Calendar API over Laravel's `Http`, no Google SDK.
 *
 * Every endpoint, scope and rule below is taken from Google's own documentation
 * (read on 2026-12-09):
 *
 * - OAuth 2.0 for web server applications, authorisation request, code exchange and
 *   refresh: https://developers.google.com/identity/protocols/oauth2/web-server
 *   `access_type=offline` is what makes Google hand out a refresh token, and "the
 *   refresh_token is only returned on the first authorization": a second consent
 *   without `prompt=consent` can come back without one, so the request always asks
 *   for it. Token endpoint `https://oauth2.googleapis.com/token`, revocation
 *   `https://oauth2.googleapis.com/revoke` (token as form parameter).
 * - When a refresh token stops working (revoked; unused for six months; password change
 *   with Gmail scopes; more than 100 live tokens per account and client, the oldest dies
 *   silently; and, for a consent screen in "Testing" with an external user type, after
 *   7 days): https://developers.google.com/identity/protocols/oauth2#expiration
 *   Refreshing then answers `invalid_grant`, and only a new consent helps. That is what
 *   {@see GoogleReauthRequired} stands for. Keep the consent screen in "In production",
 *   otherwise the link dies every week (whether Google then demands app verification for these
 *   scopes when only the host uses the project is ungeprueft).
 * - Scopes (https://developers.google.com/workspace/calendar/api/auth and the scope list at
 *   https://developers.google.com/identity/protocols/oauth2/scopes#calendar):
 *   `calendar.freebusy` ("View your availability in your calendars") is accepted by
 *   freebusy.query, `calendar.events.owned` ("See, create, change, and delete events on
 *   Google calendars you own") by events.insert/patch/delete. Nothing broader is asked for.
 * - freebusy.query: https://developers.google.com/workspace/calendar/api/v3/reference/freebusy/query
 *   POST /calendar/v3/freeBusy, body timeMin/timeMax (RFC 3339), items[].id, answer
 *   calendars.{id}.busy[] and calendars.{id}.errors[]. `calendarExpansionMax` is capped at 50,
 *   so at most 50 calendars are asked per call.
 * - calendarList.list (the calendars of one account, so the host can tick them):
 *   https://developers.google.com/workspace/calendar/api/v3/reference/calendarList/list
 *   GET /calendar/v3/users/me/calendarList with maxResults (at most 250), pageToken,
 *   minAccessRole; scope `calendar.calendarlist.readonly` ("See the list of Google calendars
 *   you're subscribed to", https://developers.google.com/workspace/calendar/api/auth). Fields
 *   id, summary, summaryOverride, primary, accessRole:
 *   https://developers.google.com/workspace/calendar/api/v3/reference/calendarList
 *   The id of the primary calendar is the account's address.
 * - events.insert / patch / delete:
 *   https://developers.google.com/workspace/calendar/api/v3/reference/events/insert
 *   A caller-chosen event id is allowed: base32hex characters (a-v, 0-9), 5 to 1024 long,
 *   unique per calendar. A UUID without dashes qualifies. The page says collisions cannot be
 *   guaranteed to be detected at creation time ("globally distributed"), so a retried insert
 *   normally answers 409 but may, rarely, leave a second event behind: that is a duplicate in
 *   the host's calendar, nothing is lost. `calendar.events.owned` covers calendars the account
 *   owns; writing into a shared calendar the account only has write access to is refused.
 *
 * Not verified against the live service (no Cloud project was available while this was
 * written): whether the keyword `primary` is accepted as a calendar id by freebusy.query
 * (the events pages document it, the freebusy page does not), whether `calendar.freebusy`
 * counts as a "sensitive" scope that needs verification, and the largest time range one
 * freebusy call accepts (the sync therefore asks in chunks of 31 days).
 */
class GoogleClient
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    public const API = 'https://www.googleapis.com/calendar/v3';

    public const SCOPE_FREEBUSY = 'https://www.googleapis.com/auth/calendar.freebusy';

    public const SCOPE_EVENTS = 'https://www.googleapis.com/auth/calendar.events.owned';

    /** Needed to list the account's calendars (calendarList.list), so the host can tick them in the CP. */
    public const SCOPE_CALENDAR_LIST = 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';

    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function redirectUri(): string
    {
        return cp_route('booking.google.callback');
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', [self::SCOPE_FREEBUSY, self::SCOPE_EVENTS, self::SCOPE_CALENDAR_LIST]),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scope: string}
     */
    public function exchangeCode(string $code): array
    {
        $response = $this->token([
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri(),
        ]);

        return [
            'access_token' => (string) $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token'),
            'expires_in' => (int) $response->json('expires_in', 3600),
            'scope' => (string) $response->json('scope', ''),
        ];
    }

    /** A valid access token, refreshed first when it has (nearly) run out. */
    public function accessToken(GoogleConnection $connection, bool $force = false): string
    {
        $token = $connection->access_token;
        $expires = $connection->access_expires_at;

        if (! $force && $token !== null && $token !== '' && $expires !== null && $expires > CarbonImmutable::now()->addSeconds(60)) {
            return $token;
        }

        $refreshToken = $connection->refresh_token;
        if ($refreshToken === null || $refreshToken === '') {
            $this->markReauth($connection);

            throw new GoogleReauthRequired;
        }

        try {
            $response = $this->token(['refresh_token' => $refreshToken, 'grant_type' => 'refresh_token']);
        } catch (GoogleReauthRequired $e) {
            $this->markReauth($connection);

            throw $e;
        }

        $connection->forceFill([
            'access_token' => (string) $response->json('access_token'),
            'access_expires_at' => CarbonImmutable::now()->addSeconds((int) $response->json('expires_in', 3600)),
            // Google does not rotate the refresh token on a refresh, but would be allowed to.
            'refresh_token' => $response->json('refresh_token') ?: $refreshToken,
        ])->save();

        return (string) $connection->access_token;
    }

    /** Best effort: the connection is dropped on our side whatever Google answers. */
    public function revoke(GoogleConnection $connection): bool
    {
        $token = $connection->refresh_token ?: $connection->access_token;
        if ($token === null || $token === '') {
            return true;
        }

        try {
            return Http::asForm()->timeout($this->timeout())->post(self::REVOKE_URL, ['token' => $token])->successful();
        } catch (Throwable) {
            // Unreachable, or the stored token no longer decrypts (APP_KEY changed): the caller drops it anyway.
            return false;
        }
    }

    /**
     * The calendars of the account (calendarList.list, paged at 250).
     *
     * @return list<array{id: string, summary: string|null, primary: bool, writable: bool}>
     */
    public function listCalendars(GoogleConnection $account): array
    {
        $found = [];
        $page = null;

        do {
            $response = $this->call($account, 'GET', '/users/me/calendarList', null, array_filter([
                'maxResults' => '250',
                'minAccessRole' => 'freeBusyReader',
                'pageToken' => $page,
            ]));

            foreach ((array) $response->json('items', []) as $item) {
                if (! is_array($item) || ! is_string($item['id'] ?? null)) {
                    continue;
                }

                $found[] = [
                    'id' => $item['id'],
                    'summary' => is_string($item['summaryOverride'] ?? $item['summary'] ?? null) ? ($item['summaryOverride'] ?? $item['summary']) : null,
                    'primary' => (bool) ($item['primary'] ?? false),
                    'writable' => in_array($item['accessRole'] ?? '', ['owner', 'writer'], true),
                ];
            }

            $page = $response->json('nextPageToken');
        } while (is_string($page) && $page !== '' && count($found) < 2000);

        return $found;
    }

    /**
     * Busy periods of several calendars of one account in one call.
     *
     * Per calendar either the UTC pairs or the error Google reported for it (notFound, forbidden ...),
     * which is not the same as "no busy periods".
     *
     * @param  list<string>  $calendarIds
     * @return array<string, array{busy: list<array{CarbonImmutable, CarbonImmutable}>, error: string|null}>
     */
    public function freeBusy(GoogleConnection $account, CarbonImmutable $from, CarbonImmutable $to, array $calendarIds): array
    {
        $response = $this->call($account, 'POST', '/freeBusy', [
            'timeMin' => $from->utc()->toIso8601ZuluString(),
            'timeMax' => $to->utc()->toIso8601ZuluString(),
            'timeZone' => 'UTC',
            // The page documents a maximum of 50 for calendarExpansionMax: the caller sends at most that many.
            'calendarExpansionMax' => min(50, count($calendarIds)),
            'items' => array_map(fn (string $id) => ['id' => $id], $calendarIds),
        ]);

        // Not `json('calendars.'.$id)`: a calendar id is usually an address and its dots would be read as nesting.
        $calendars = (array) $response->json('calendars', []);
        $result = [];

        foreach ($calendarIds as $id) {
            $entry = $calendars[$id] ?? (count($calendarIds) === 1 && count($calendars) === 1 ? reset($calendars) : null);

            if (! is_array($entry)) {
                $result[$id] = ['busy' => [], 'error' => 'Google answered without this calendar.'];

                continue;
            }

            $errors = $entry['errors'] ?? [];
            if ($errors !== []) {
                $result[$id] = ['busy' => [], 'error' => 'Google could not compute free/busy: '.(string) ($errors[0]['reason'] ?? 'unknown')];

                continue;
            }

            $busy = [];
            foreach ($entry['busy'] ?? [] as $period) {
                $busy[] = [CarbonImmutable::parse($period['start'])->utc(), CarbonImmutable::parse($period['end'])->utc()];
            }
            $result[$id] = ['busy' => $busy, 'error' => null];
        }

        return $result;
    }

    /**
     * `$conference` sets `conferenceDataVersion=1`, without which Google ignores `conferenceData` on the event
     * (https://developers.google.com/workspace/calendar/api/guides/create-events#conferencing).
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function insertEvent(GoogleConnection $connection, string $calendarId, array $event, bool $conference = false): array
    {
        return (array) $this->call($connection, 'POST', '/calendars/'.rawurlencode($calendarId).'/events', $event, ['sendUpdates' => 'none'] + ($conference ? ['conferenceDataVersion' => '1'] : []))->json();
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function patchEvent(GoogleConnection $connection, string $calendarId, string $eventId, array $event, bool $conference = false): array
    {
        return (array) $this->call($connection, 'PATCH', '/calendars/'.rawurlencode($calendarId).'/events/'.rawurlencode($eventId), $event, ['sendUpdates' => 'none'] + ($conference ? ['conferenceDataVersion' => '1'] : []))->json();
    }

    /**
     * One event, read again: Google fills in the Meet link asynchronously (`createRequest.status.statusCode`
     * is `pending` until it is ready): https://developers.google.com/workspace/calendar/api/v3/reference/events
     *
     * @return array<string, mixed>
     */
    public function getEvent(GoogleConnection $connection, string $calendarId, string $eventId): array
    {
        return (array) $this->call($connection, 'GET', '/calendars/'.rawurlencode($calendarId).'/events/'.rawurlencode($eventId))->json();
    }

    public function deleteEvent(GoogleConnection $connection, string $calendarId, string $eventId): void
    {
        try {
            $this->call($connection, 'DELETE', '/calendars/'.rawurlencode($calendarId).'/events/'.rawurlencode($eventId), null, ['sendUpdates' => 'none']);
        } catch (GoogleException $e) {
            // Gone already (404) or deleted before (410): that is what was wanted.
            if (! in_array($e->status, [404, 410], true)) {
                throw $e;
            }
        }
    }

    /** The id Google gets for a booking: its uuid without dashes (base32hex rule above). */
    public static function eventId(string $externalId, int $generation = 0): string
    {
        if ($generation > 0) {
            // A fresh id for when the first one is taken by an event the host deleted in Google.
            return substr(md5($externalId.'~'.$generation), 0, 32);
        }

        // A session key or a participant's key (`{external_id}#{host_id}`) is hashed: stripping it would let it run into a booking's id.
        if (str_starts_with($externalId, 'session-') || str_contains($externalId, '#')) {
            return substr(md5($externalId), 0, 32);
        }

        $id = preg_replace('/[^a-v0-9]/', '', strtolower($externalId)) ?? '';

        return strlen($id) >= 5 ? $id : substr(md5($externalId), 0, 32);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $query
     */
    private function call(GoogleConnection $connection, string $method, string $path, ?array $body = null, array $query = []): Response
    {
        $response = $this->send($connection, $method, $path, $body, $query, force: false);

        // A token can be revoked before its clock says so: one retry with a fresh one.
        if ($response->status() === 401) {
            $response = $this->send($connection, $method, $path, $body, $query, force: true);
        }

        if ($response->status() === 401) {
            // A fresh token was refused as well: only a new consent helps, show it instead of retrying for ever.
            $this->markReauth($connection);

            throw new GoogleReauthRequired;
        }

        if ($response->successful()) {
            return $response;
        }

        $reason = (string) ($response->json('error.errors.0.reason') ?? $response->json('error.status') ?? '');
        $message = (string) ($response->json('error.message') ?? 'HTTP '.$response->status());
        $rateLimited = $response->status() === 429
            || ($response->status() === 403 && in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'], true));

        throw new GoogleException(
            'Google Calendar: '.$message.($reason !== '' ? ' ('.$reason.')' : ''),
            retryable: $rateLimited || $response->status() >= 500,
            status: $response->status(),
            reason: $reason !== '' ? $reason : null,
        );
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string>  $query
     */
    private function send(GoogleConnection $connection, string $method, string $path, ?array $body, array $query, bool $force): Response
    {
        $request = $this->http()->withToken($this->accessToken($connection, $force));
        $url = self::API.$path;

        try {
            return match ($method) {
                'POST' => $request->withQueryParameters($query)->post($url, $body ?? []),
                'PATCH' => $request->withQueryParameters($query)->patch($url, $body ?? []),
                'DELETE' => $request->withQueryParameters($query)->delete($url),
                default => $request->withQueryParameters($query)->get($url),
            };
        } catch (ConnectionException $e) {
            throw new GoogleException('Google Calendar is not reachable.', retryable: true);
        }
    }

    /** @param array<string, string> $form */
    private function token(array $form): Response
    {
        try {
            $response = Http::asForm()->timeout($this->timeout())->post(self::TOKEN_URL, $form + [
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
            ]);
        } catch (ConnectionException) {
            throw new GoogleException('Google sign-in is not reachable.', retryable: true);
        }

        if ($response->successful()) {
            return $response;
        }

        $error = (string) $response->json('error', '');
        if ($error === 'invalid_grant') {
            throw new GoogleReauthRequired;
        }

        // `error_description` never carries a token, but is cut anyway: it ends up in the CP.
        throw new GoogleException(
            'Google sign-in failed: '.mb_substr($error.' '.(string) $response->json('error_description', ''), 0, 200),
            retryable: $response->status() >= 500,
            status: $response->status(),
            reason: $error !== '' ? $error : null,
        );
    }

    private function markReauth(GoogleConnection $connection): void
    {
        $connection->forceFill([
            'status' => GoogleConnection::STATUS_REAUTH,
            'access_token' => null,
            'access_expires_at' => null,
        ])->save();
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout($this->timeout());
    }

    private function timeout(): int|float
    {
        return ConferenceBudget::timeout(max(1, (int) config('statamic-booking.native.google.timeout_seconds', 10)));
    }

    private function clientId(): string
    {
        return trim((string) config('statamic-booking.native.google.client_id'));
    }

    private function clientSecret(): string
    {
        return trim((string) config('statamic-booking.native.google.client_secret'));
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Native\Conference\ConferenceBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class MicrosoftClient
{
    public const API = 'https://graph.microsoft.com/v1.0';

    // Calendars.Read ist für reine Leseverbindungen, ReadWrite deckt Lesen und Schreiben ab.
    // ReadBasic ist für calendarView erlaubt, Microsoft nennt aber keine vollständige Liste
    // der Event-Eigenschaften für diesen Scope. Wir benötigen showAs für die Belegt-Prüfung.
    // https://learn.microsoft.com/graph/permissions-reference#calendarsreadbasic
    public const SCOPES = 'offline_access User.Read Calendars.Read Calendars.ReadWrite';

    public function configured(): bool
    {
        return $this->credential('client_id') !== '' && $this->credential('client_secret') !== '';
    }

    public function redirectUri(): string
    {
        return cp_route('booking.microsoft.callback');
    }

    // https://learn.microsoft.com/entra/identity-platform/v2-oauth2-auth-code-flow
    public function authorizationUrl(string $state): string
    {
        return $this->identityUrl('authorize').'?'.http_build_query([
            'client_id' => $this->credential('client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'scope' => self::SCOPES,
            'prompt' => 'select_account',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token: string, access_expires_at: CarbonImmutable, refresh_token: string|null, scope: string|null} */
    public function exchangeCode(string $code): array
    {
        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'scope' => self::SCOPES,
        ]);
    }

    /** @return array{id: string, email: string|null} */
    public function profile(string $token): array
    {
        // https://learn.microsoft.com/graph/api/user-get
        $result = $this->successful($this->send($token, 'GET', self::API.'/me', ['$select' => 'id,mail,userPrincipalName']));
        $id = $result->json('id');
        if (! is_string($id) || $id === '') {
            throw $this->invalidResponse();
        }

        return ['id' => $id, 'email' => $this->nonEmptyString($result->json('mail')) ?? $this->nonEmptyString($result->json('userPrincipalName'))];
    }

    /** @return list<array{id: string, summary: string|null, primary: bool, writable: bool}> */
    public function listCalendars(MicrosoftConnection $account): array
    {
        // https://learn.microsoft.com/graph/api/user-list-calendars
        // https://learn.microsoft.com/graph/api/resources/calendar
        $calendars = [];
        foreach ($this->pages($account, '/me/calendars', ['$select' => 'id,name,isDefaultCalendar,canEdit']) as $item) {
            $id = $this->nonEmptyString($item['id'] ?? null);
            if ($id === null) {
                throw $this->invalidResponse();
            }

            $calendars[] = [
                'id' => $id,
                'summary' => $this->nonEmptyString($item['name'] ?? null),
                'primary' => ($item['isDefaultCalendar'] ?? null) === true,
                'writable' => ($item['canEdit'] ?? null) === true,
            ];
        }

        return $calendars;
    }

    /**
     * @param  array<string, true>  $ownEvents
     * @param  array<string, true>  $ownTransactions
     * @return list<array{string, string}>
     */
    public function busy(MicrosoftConnection $account, string $calendarId, CarbonImmutable $from, CarbonImmutable $to, array $ownEvents, array $ownTransactions): array
    {
        // getSchedule unterstützt keine privaten Konten: https://learn.microsoft.com/graph/api/calendar-getschedule
        // calendarView expandiert Serien und liefert auch ganztägige Instanzen mit Start und exklusivem Ende.
        // https://learn.microsoft.com/graph/api/user-list-calendarview
        $path = '/me/calendars/'.rawurlencode($calendarId).'/calendarView';
        $query = [
            'startDateTime' => $from->utc()->toIso8601ZuluString(),
            'endDateTime' => $to->utc()->toIso8601ZuluString(),
            '$select' => 'id,start,end,showAs,isCancelled,transactionId',
        ];
        $busy = [];

        foreach ($this->pages($account, $path, $query) as $item) {
            if (($item['isCancelled'] ?? null) === true || isset($ownEvents[$item['id'] ?? '']) || isset($ownTransactions[$item['transactionId'] ?? ''])) {
                continue;
            }

            $status = $item['showAs'] ?? null;
            if (! is_string($status)) {
                throw $this->invalidResponse();
            }
            // Outlook zählt workingElsewhere als frei in seiner Verfügbarkeitsansicht.
            // https://learn.microsoft.com/graph/api/resources/scheduleinformation
            if (! in_array($status, ['busy', 'oof', 'tentative'], true)) {
                continue;
            }

            $start = $this->eventTime($item['start'] ?? null);
            $end = $this->eventTime($item['end'] ?? null);
            if ($end > $start) {
                $busy[] = [$start->toIso8601ZuluString(), $end->toIso8601ZuluString()];
            }
        }

        return $busy;
    }

    /** The id of the event that carries this transactionId in the window, if there is one. */
    public function findEventByTransaction(MicrosoftConnection $account, string $calendarId, CarbonImmutable $from, CarbonImmutable $to, string $transactionId): ?string
    {
        // https://learn.microsoft.com/graph/api/user-list-calendarview
        $query = [
            'startDateTime' => $from->utc()->toIso8601ZuluString(),
            'endDateTime' => $to->utc()->toIso8601ZuluString(),
            '$select' => 'id,transactionId',
        ];
        foreach ($this->pages($account, '/me/calendars/'.rawurlencode($calendarId).'/calendarView', $query) as $item) {
            if (($item['transactionId'] ?? null) === $transactionId && is_string($item['id'] ?? null) && $item['id'] !== '') {
                return $item['id'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $event */
    public function insertEvent(MicrosoftConnection $account, string $calendarId, array $event): string
    {
        // https://learn.microsoft.com/graph/api/calendar-post-events
        $response = $this->call($account, 'POST', self::API.'/me/calendars/'.rawurlencode($calendarId).'/events', body: $event);

        return $this->nonEmptyString($response->json('id')) ?? throw $this->invalidResponse();
    }

    /** @param array<string, mixed> $event */
    public function patchEvent(MicrosoftConnection $account, string $id, array $event): void
    {
        // https://learn.microsoft.com/graph/api/event-update
        $this->call($account, 'PATCH', self::API.'/me/events/'.rawurlencode($id), body: $event);
    }

    /**
     * Whether the event is an online meeting and its join link. Graph fills `onlineMeeting` once `isOnlineMeeting` is set
     * on create or update: https://learn.microsoft.com/graph/api/resources/event (the property cannot be changed again
     * afterwards).
     *
     * @return array{enabled: bool, join_url: string|null}
     */
    public function onlineMeeting(MicrosoftConnection $account, string $id): array
    {
        // https://learn.microsoft.com/graph/api/event-get
        $response = $this->call($account, 'GET', self::API.'/me/events/'.rawurlencode($id), ['$select' => 'isOnlineMeeting,onlineMeeting']);
        $join = $response->json('onlineMeeting.joinUrl');

        return ['enabled' => (bool) $response->json('isOnlineMeeting', false), 'join_url' => is_string($join) && $join !== '' ? $join : null];
    }

    public function deleteEvent(MicrosoftConnection $account, string $id): void
    {
        // https://learn.microsoft.com/graph/api/event-delete
        try {
            $this->call($account, 'DELETE', self::API.'/me/events/'.rawurlencode($id));
        } catch (MicrosoftException $e) {
            if (! in_array($e->status, [404, 410], true)) {
                throw $e;
            }
        }
    }

    private function eventTime(mixed $value): CarbonImmutable
    {
        // Outlook liefert mit Prefer: outlook.timezone="UTC" dateTime ohne Offset und timeZone UTC.
        // https://learn.microsoft.com/graph/api/resources/datetimetimezone
        $dateTime = is_array($value) ? ($value['dateTime'] ?? null) : null;
        if (! is_string($dateTime) || $dateTime === '') {
            throw $this->invalidResponse();
        }

        return CarbonImmutable::parse($dateTime, 'UTC')->utc();
    }

    /**
     * @param  array<string, string>  $query
     * @return iterable<array<string, mixed>>
     */
    private function pages(MicrosoftConnection $account, string $path, array $query): iterable
    {
        $url = self::API.$path;
        $seen = [];

        do {
            // Der Skip-Token steckt bereits in der vollständigen URL. Bearer-Token bleiben bei Graph.
            // https://learn.microsoft.com/graph/paging
            if (! str_starts_with($url, self::API.'/') || isset($seen[$url])) {
                throw $this->invalidResponse();
            }
            $seen[$url] = true;
            $result = $this->call($account, 'GET', $url, $query);
            $items = $result->json('value');
            if (! is_array($items) || ! array_is_list($items)) {
                throw $this->invalidResponse();
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw $this->invalidResponse();
                }
                yield $item;
            }
            $url = $result->json()['@odata.nextLink'] ?? null;
            $query = [];
        } while (is_string($url) && $url !== '');
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>  $body
     */
    private function call(MicrosoftConnection $account, string $method, string $url, array $query = [], array $body = []): Response
    {
        $token = $this->accessToken($account);
        $response = $this->send($token, $method, $url, $query, $body);
        if ($response->status() === 401) {
            $token = $this->accessToken($account, rejected: $token);
            $response = $this->send($token, $method, $url, $query, $body);
        }
        if ($response->status() === 401) {
            $this->markReauth($account);

            throw new MicrosoftReauthRequired;
        }

        return $this->successful($response);
    }

    private function accessToken(MicrosoftConnection $account, ?string $rejected = null): string
    {
        $account->refresh();
        if (! $account->isConnected()) {
            throw new MicrosoftReauthRequired;
        }

        $token = $account->access_token;
        if ($token !== null && $token !== $rejected && $account->access_expires_at !== null && $account->access_expires_at > CarbonImmutable::now()->addMinute()) {
            return $token;
        }

        $refreshToken = $account->refresh_token;
        if ($refreshToken === null || $refreshToken === '') {
            $this->markReauth($account);

            throw new MicrosoftReauthRequired;
        }

        try {
            $tokens = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        } catch (MicrosoftReauthRequired $e) {
            $this->markReauth($account);

            throw $e;
        }

        // Save a rotated token atomically with the access token. A concurrent refresh or
        // a new consent may already have replaced this grant while the request was in flight.
        $account->fill($tokens);
        $account->refresh_token = $tokens['refresh_token'] ?? $refreshToken;
        $account->scope = $tokens['scope'] ?? $account->getRawOriginal('scope');
        $this->saveGrant($account, $account->getDirty());
        $account->refresh();
        if (! $account->isConnected() || $account->access_token === null) {
            throw new MicrosoftReauthRequired;
        }

        return $account->access_token;
    }

    /** @param array<string, mixed> $values */
    private function saveGrant(MicrosoftConnection $account, array $values): void
    {
        MicrosoftConnection::query()->whereKey($account->id)
            ->where('access_token', $account->getRawOriginal('access_token'))
            ->where('refresh_token', $account->getRawOriginal('refresh_token'))
            ->update($values);
    }

    private function markReauth(MicrosoftConnection $account): void
    {
        $this->saveGrant($account, ['status' => MicrosoftConnection::STATUS_REAUTH, 'access_token' => null, 'access_expires_at' => null]);
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>  $body
     */
    private function send(string $token, string $method, string $url, array $query, array $body = []): Response
    {
        try {
            // https://learn.microsoft.com/graph/outlook-immutable-id
            $request = Http::acceptJson()->asJson()->withToken($token)->withoutRedirecting()->timeout($this->timeout())
                ->withHeaders(['Prefer' => 'outlook.timezone="UTC", IdType="ImmutableId"']);

            return $request->send($method, $url, $method === 'GET' ? ($query === [] ? [] : ['query' => $query]) : ['json' => $body]);
        } catch (ConnectionException) {
            throw new MicrosoftException(__('statamic-booking::cp.microsoft_unreachable'), retryable: true);
        }
    }

    /**
     * @param  array<string, string>  $form
     * @return array{access_token: string, access_expires_at: CarbonImmutable, refresh_token: string|null, scope: string|null}
     */
    private function token(array $form): array
    {
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->timeout($this->timeout())
                ->post($this->identityUrl('token'), $form + [
                    'client_id' => $this->credential('client_id'),
                    'client_secret' => $this->credential('client_secret'),
                ]);
        } catch (ConnectionException) {
            throw new MicrosoftException(__('statamic-booking::cp.microsoft_unreachable'), retryable: true);
        }

        if ($response->json('error') === 'invalid_grant') {
            throw new MicrosoftReauthRequired;
        }
        $this->successful($response);
        $accessToken = $this->nonEmptyString($response->json('access_token')) ?? throw $this->invalidResponse();

        return [
            'access_token' => $accessToken,
            'access_expires_at' => CarbonImmutable::now()->addSeconds((int) $response->json('expires_in', 3600)),
            'refresh_token' => $this->nonEmptyString($response->json('refresh_token')),
            'scope' => $this->nonEmptyString($response->json('scope')),
        ];
    }

    private function successful(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        $retryable = $status === 429 || $status >= 500;
        $retryAfter = null;
        $header = $response->header('Retry-After');
        // https://learn.microsoft.com/graph/throttling
        if ($retryable && $header !== '') {
            $date = ctype_digit($header) ? false : strtotime($header);
            $retryAfter = ctype_digit($header) ? (int) $header : ($date === false ? null : max(0, $date - CarbonImmutable::now()->timestamp));
        }

        // Provider error bodies can include private details. Persist only the HTTP status.
        throw new MicrosoftException(__('statamic-booking::cp.microsoft_http_error', ['status' => $status]), $retryable, $status, $retryAfter);
    }

    private function invalidResponse(): MicrosoftException
    {
        return new MicrosoftException(__('statamic-booking::cp.microsoft_invalid_response'), retryable: true);
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function identityUrl(string $endpoint): string
    {
        $tenant = trim((string) config('statamic-booking.native.microsoft.tenant', 'common')) ?: 'common';

        return 'https://login.microsoftonline.com/'.rawurlencode($tenant).'/oauth2/v2.0/'.$endpoint;
    }

    private function credential(string $key): string
    {
        return trim((string) config('statamic-booking.native.microsoft.'.$key));
    }

    private function timeout(): int|float
    {
        return ConferenceBudget::timeout(max(1, (int) config('statamic-booking.native.microsoft.timeout_seconds', 10)));
    }
}

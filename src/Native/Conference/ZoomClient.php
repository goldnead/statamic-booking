<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * The Zoom Meeting API over Laravel's `Http`, no SDK. Server-to-Server OAuth.
 *
 * Taken from Zoom's documentation (read on 2026-12-09):
 *
 * - Token: `POST https://zoom.us/oauth/token`, HTTP Basic with client id and secret, form fields
 *   `grant_type=account_credentials` and `account_id`. The token lives one hour and there is no refresh
 *   token, a new one is requested the same way: https://developers.zoom.us/docs/internal-apps/s2s-oauth/
 * - Create: `POST /users/{userId}/meetings`, 201, answers `id` and `join_url`. Granular scope
 *   `meeting:write:meeting:admin`. `start_time` in the format `yyyy-MM-ddTHH:mm:ssZ` is GMT, `duration` is
 *   1 to 1440 minutes, `settings.waiting_room`, `settings.join_before_host` (ignored while the waiting room
 *   is on), `settings.approval_type` 2 = no registration. Zoom has no client supplied request id, so the
 *   booking id goes into `agenda` (max 2000 characters): https://developers.zoom.us/docs/api/meetings/
 * - Update: `PATCH /meetings/{meetingId}`, granular scope `meeting:update:meeting:admin`. The new
 *   `start_time` has to be in the future.
 * - Delete: `DELETE /meetings/{meetingId}`, granular scope `meeting:delete:meeting:admin`; a missing meeting
 *   answers error code 3001 ("Meeting does not exist"), which counts as deleted.
 * - List: `GET /users/{userId}/meetings` finds a meeting again whose create answer got lost, see {@see self::findMeetingByAgenda()};
 *   it needs the granular scope `meeting:read:list_meetings:admin` as well.
 * - Meeting ids are long integers: they are stored as strings here.
 *
 * Not verified against a live Zoom account: whether `me` works with a Server-to-Server app (Zoom documents
 * `me` for user-level apps; an account-level app should pass the host's e-mail or id: see the `user` config)
 * and the exact rate limit headers on 429.
 */
class ZoomClient
{
    public const TOKEN_URL = 'https://zoom.us/oauth/token';

    public const API = 'https://api.zoom.us/v2';

    /** Pages of the meeting list read when a lost create answer is looked for (30 meetings each). */
    public const LOOKUP_PAGES = 10;

    public function configured(): bool
    {
        return $this->setting('account_id') !== '' && $this->setting('client_id') !== '' && $this->setting('client_secret') !== '';
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{id: string, join_url: string}
     */
    public function createMeeting(array $body): array
    {
        $response = $this->call('POST', '/users/'.rawurlencode($this->setting('user', 'me')).'/meetings', $body);
        $id = $response->json('id');
        $url = $response->json('join_url');
        if ((! is_int($id) && ! is_string($id)) || $id === '' || ! is_string($url) || $url === '') {
            throw new ZoomException('Zoom answered without a meeting id or join link.', retryable: false);
        }

        return ['id' => (string) $id, 'join_url' => $url];
    }

    /**
     * Finds the meeting a lost create answer left behind: a scheduled meeting of the host whose `agenda` is the given one.
     *
     * `GET /users/{userId}/meetings` (type `scheduled`, the default), granular scope `meeting:read:list_meetings:admin`;
     * every item carries `id`, `join_url` and `agenda` (cut to 250 characters, ours is far shorter); the list pages with
     * `next_page_token`: https://developers.zoom.us/docs/api/meetings/ (List meetings, read on 2026-12-09).
     * The page size is left at Zoom's default (30), because its maximum is not given there: at most
     * {@see self::LOOKUP_PAGES} pages are read.
     *
     * @return array{id: string, join_url: string}|null
     */
    public function findMeetingByAgenda(string $agenda): ?array
    {
        $path = '/users/'.rawurlencode($this->setting('user', 'me')).'/meetings';
        $token = null;

        for ($page = 0; $page < self::LOOKUP_PAGES; $page++) {
            $response = $this->call('GET', $path.($token === null ? '' : '?next_page_token='.rawurlencode($token)));

            foreach ((array) $response->json('meetings', []) as $meeting) {
                if (! is_array($meeting)) {
                    continue;
                }
                $id = $meeting['id'] ?? null;
                $url = $meeting['join_url'] ?? null;
                if (($meeting['agenda'] ?? null) === $agenda && (is_int($id) || is_string($id)) && $id !== '' && is_string($url) && $url !== '') {
                    return ['id' => (string) $id, 'join_url' => $url];
                }
            }

            $token = $response->json('next_page_token');
            if (! is_string($token) || $token === '') {
                return null;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $body */
    public function updateMeeting(string $id, array $body): void
    {
        $this->call('PATCH', '/meetings/'.rawurlencode($id), $body);
    }

    public function deleteMeeting(string $id): void
    {
        try {
            $this->call('DELETE', '/meetings/'.rawurlencode($id));
        } catch (ZoomException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }
    }

    /** @param array<string, mixed>|null $body */
    private function call(string $method, string $path, ?array $body = null): Response
    {
        $response = $this->send($method, $path, $body, force: false);
        if ($response->status() === 401) {
            // A token can be revoked before its hour is up: one retry with a fresh one.
            $response = $this->send($method, $path, $body, force: true);
        }

        if ($response->successful()) {
            return $response;
        }

        // Only Zoom's own message (never the request) goes into the exception, cut short: it ends up in the CP.
        $message = mb_substr((string) $response->json('message', ''), 0, 200);

        throw new ZoomException(
            'Zoom: HTTP '.$response->status().($message !== '' ? ' '.$message : ''),
            retryable: $response->status() === 429 || $response->status() >= 500,
            status: $response->status(),
            configuration: in_array($response->status(), [400, 401, 403], true),
        );
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $method, string $path, ?array $body, bool $force): Response
    {
        try {
            $request = Http::acceptJson()->asJson()->withToken($this->token($force))
                ->timeout(ConferenceBudget::timeout($this->timeout()));

            return $request->send($method, self::API.$path, $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            throw new ZoomException('Zoom is not reachable.', retryable: true);
        }
    }

    private function token(bool $force): string
    {
        $key = 'statamic-booking:zoom-token:'.sha1($this->setting('account_id').'|'.$this->setting('client_id'));
        if ($force) {
            Cache::forget($key);
        }

        // Encrypted in the cache: a bearer token for the host's Zoom account must not sit there in clear text.
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                // APP_KEY changed: ask for a new one.
            }
        }

        if (! $this->configured()) {
            throw new ZoomException('Zoom credentials are not set.', retryable: false, configuration: true, reason: 'zoom_not_configured');
        }

        try {
            $response = Http::asForm()->acceptJson()
                ->withBasicAuth($this->setting('client_id'), $this->setting('client_secret'))
                ->timeout(ConferenceBudget::timeout($this->timeout()))
                ->post(self::TOKEN_URL, ['grant_type' => 'account_credentials', 'account_id' => $this->setting('account_id')]);
        } catch (ConnectionException) {
            throw new ZoomException('Zoom sign-in is not reachable.', retryable: true);
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            $reason = mb_substr((string) $response->json('reason', $response->json('error', '')), 0, 120);

            throw new ZoomException('Zoom refused the sign-in: HTTP '.$response->status().($reason !== '' ? ' '.$reason : ''),
                retryable: $response->status() === 429 || $response->status() >= 500, status: $response->status(), configuration: $response->status() < 500);
        }

        // The token lives 3600 s; a margin keeps a request from carrying one that expires on the way.
        Cache::put($key, Crypt::encryptString($token), max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    private function timeout(): int
    {
        return max(1, (int) config('statamic-booking.native.zoom.timeout_seconds', 10));
    }

    private function setting(string $key, string $default = ''): string
    {
        $value = config('statamic-booking.native.zoom.'.$key);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}

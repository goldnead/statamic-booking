<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Ics;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes the host's CalDAV calendar show what the booking table says: one event per own booking that
 * stands, none for one that is cancelled, declined, expired or still waiting for payment.
 *
 * Like the Google and Outlook writers it states the *wanted end result* and compares it with what was sent
 * last (`state_hash`), so jobs may run late, twice or out of order and the calendar still ends up right.
 * A retry after a half-finished attempt cannot create a second event: the address of the calendar object
 * resource and its UID are derived from the booking, and a create is `PUT` with `If-None-Match: *`
 * (RFC 4791 5.3.2, https://www.rfc-editor.org/rfc/rfc4791#section-5.3.2). When that answers 412 (RFC 7232 3.2,
 * https://www.rfc-editor.org/rfc/rfc7232#section-3.2) the resource exists already: its state is read and
 * brought to the wanted one with `If-Match`.
 *
 * The event has no attendees and no METHOD (RFC 4791 4.1 forbids METHOD in a calendar object resource):
 * the guest gets the mail with the ICS from the addon.
 */
class CalDavEventSync
{
    public function __construct(private readonly CalDavClient $client) {}

    public static function uid(string $externalId): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return 'booking-'.$externalId.'@'.$host;
    }

    /** @param  string  $externalId  The key of the event: a booking's `external_id`, `session-{id}` or `{external_id}#{host_id}`. */
    public function sync(string $externalId): void
    {
        $subject = CalendarSubject::resolve($externalId);
        // The event goes to the target of the subject's host: a host without one has nothing to do.
        // A key whose booking is gone has no host of its own (the default host stands in): its event only has to go, from the
        // account that holds it, and the default host's account is neither written to nor cleared of an error because of it.
        $target = $subject->hostKnown ? CalDavCalendarEntry::target($subject->host) : null;
        if ($target === null) {
            // An event that must go is taken out of the account that holds it, whoever the host is.
            if ($this->payloadFor($subject) === null) {
                $this->removePrevious($externalId);
            }

            return;
        }

        $account = $target->account;
        $payload = $this->payloadFor($subject);
        $mapping = CalDavEvent::query()->where('booking_external_id', $externalId)->first();

        if ($payload === null) {
            // The account that holds the event is the one shown to work, after a change of host not the current target's.
            $holder = $mapping === null ? $account : (CalDavConnection::query()->find($mapping->caldav_id) ?? $account);
            if ($mapping !== null) {
                $this->remove($mapping);
            }
            $this->clearError($holder);

            return;
        }

        if ($mapping !== null && ! $this->sameCalendar($mapping, $target)) {
            // Like Google: an old account that cannot be reached (new password needed, revoked) must not block the new target.
            $this->remove($mapping, tolerant: true);
            $mapping = null;
        }

        $hash = $this->hash($payload, $target);
        if ($mapping !== null && $mapping->state_hash === $hash) {
            $this->clearError($account);

            return;
        }

        // A mapping without a confirmed state (the answer of the first PUT never arrived) may or may not
        // have an event on the server: it goes through the create path, which finds out.
        if ($mapping === null || $mapping->state_hash === '') {
            $this->create($account, $target, $externalId, $payload, $hash);
        } else {
            $this->change($account, $mapping, $payload, $hash);
        }

        $this->clearError($account);
    }

    /** Whether the server already shows this booking the way it should (no job needed). */
    public function isCurrent(CalendarSubject $subject, ?CalDavEvent $mapping, CalDavCalendarEntry $target): bool
    {
        $payload = $this->payloadFor($subject);

        if ($payload === null) {
            return $mapping === null;
        }

        return $mapping !== null && $this->sameCalendar($mapping, $target) && $mapping->state_hash === $this->hash($payload, $target);
    }

    public function removePrevious(string $externalId): void
    {
        $mapping = CalDavEvent::query()->where('booking_external_id', $externalId)->first();
        if ($mapping === null) {
            return;
        }

        try {
            // The old provider is no longer the target: its account is not blamed for a failure.
            $this->remove($mapping, recordErrors: false);
        } catch (CalDavException $e) {
            // An account that needs a new password or lost its rights will not recover by itself.
            // Keeping the mapping would retry every catch-up run for ever.
            if (! $e instanceof CalDavReauthRequired && ! in_array($e->status, [401, 403], true)) {
                throw $e;
            }

            Log::warning('statamic-booking: an old CalDAV event could not be removed any more and was left behind.', [
                'booking_external_id' => $externalId,
                'status' => $e->status,
            ]);
            $mapping->delete();
        }
    }

    /** @param  array<string, string|null>  $payload */
    private function create(CalDavConnection $account, CalDavCalendarEntry $target, string $externalId, array $payload, string $hash): void
    {
        $href = $this->resourceUrl($target->url, $externalId);
        $ics = $this->render($payload);

        // Written before the request, with an empty state: when the answer is lost, an event may stand on the
        // server that no mapping knows, and a later cancellation or a changed target would never remove it.
        $mapping = CalDavEvent::query()->firstOrNew(['booking_external_id' => $externalId]);
        $mapping->fill(['caldav_id' => $account->id, 'calendar_url' => $target->url, 'uid' => $payload['uid'], 'href' => $href]);
        if (! $mapping->exists) {
            $mapping->fill(['etag' => null, 'state_hash' => '']);
        }
        $mapping->save();

        $known = false;
        try {
            $response = $this->client->put($account, $href, $ics, null);

            if (! $response->successful()) {
                // 412: an earlier attempt got through. 403 no-uid-conflict: the UID is taken by another resource.
                // 409: the calendar is gone or its parent is missing, which reading the resource shows.
                // Anything else (403 on a calendar that may not be written to) is a refusal, not a state to adjust.
                $conflict = $this->client->conflictHref($response, $href);
                if ($conflict === null && ! in_array($response->status(), [409, 412], true)) {
                    throw $this->rejected($response);
                }

                $href = $conflict ?? $href;
                $etag = $this->existing($account, $href);
                // The event exists: the mapping now says where and in which version, whatever the next PUT answers.
                $known = true;
                $mapping->update(['href' => $href, 'etag' => $etag]);
                $response = $this->client->put($account, $href, $ics, $etag);

                if (! $response->successful()) {
                    throw $this->rejected($response);
                }
            }
        } catch (CalDavException $e) {
            // A definitive rejection of the first attempt created nothing: no mapping stays behind.
            if (! $known && $mapping->wasRecentlyCreated && ! $e->retryable) {
                $mapping->delete();
            }

            throw $e;
        }

        $mapping->update([
            'href' => $href,
            'etag' => $this->etagOf($account, $response, $href),
            'state_hash' => $hash,
            'synced_at' => CarbonImmutable::now(),
        ]);
    }

    /** @param  array<string, string|null>  $payload */
    private function change(CalDavConnection $account, CalDavEvent $mapping, array $payload, string $hash): void
    {
        $ics = $this->render($payload);

        try {
            $etag = $mapping->etag ?? $this->client->etag($account, $mapping->href);
        } catch (CalDavException $e) {
            if ($e->status === 404) {
                // The host removed the event on the server on purpose: do not put it back on every change.
                $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);

                return;
            }

            throw $e;
        }

        $response = $this->client->put($account, $mapping->href, $ics, $etag);
        if ($response->status() === 412) {
            // Changed on the server since: the wanted state wins, on top of what is there now.
            try {
                $response = $this->client->put($account, $mapping->href, $ics, $this->existing($account, $mapping->href));
            } catch (CalDavException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }

                // Gone between the two requests: the host removed it, do not put it back.
                $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);

                return;
            }
        }

        if ($response->status() === 404) {
            $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);

            return;
        }

        if (! $response->successful()) {
            throw $this->rejected($response);
        }

        $mapping->update(['etag' => $this->etagOf($account, $response, $mapping->href), 'state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);
    }

    /**
     * With `$tolerant` (the target moved) an old account that cannot be reached must not hold up the new
     * event: it is reported and the old event is left behind, as Google does.
     */
    private function remove(CalDavEvent $mapping, bool $tolerant = false, bool $recordErrors = true): void
    {
        $account = CalDavConnection::query()->find($mapping->caldav_id);
        if ($account !== null) {
            try {
                $response = $this->client->delete($account, $mapping->href, $mapping->etag);
                if ($response->status() === 412) {
                    // Changed on the server since: delete that version, the booking is gone.
                    try {
                        $response = $this->client->delete($account, $mapping->href, $this->existing($account, $mapping->href));
                    } catch (CalDavException $gone) {
                        if ($gone->status !== 404) {
                            throw $gone;
                        }
                    }
                }

                if (! $response->successful() && ! in_array($response->status(), [404, 410], true)) {
                    throw $this->rejected($response);
                }
            } catch (CalDavException $e) {
                if ($tolerant) {
                    report($e);
                    $mapping->delete();

                    return;
                }
                if ($recordErrors) {
                    $this->recordError($account, $e->getMessage());
                }

                throw $e;
            }
            if ($recordErrors) {
                $this->clearError($account);
            }
        }

        $mapping->delete();
    }

    /** The current ETag of a resource that is known to exist. */
    private function existing(CalDavConnection $account, string $href): string
    {
        $etag = $this->client->etag($account, $href);

        return $etag ?? throw new CalDavException(__('statamic-booking::cp.caldav_invalid_response'));
    }

    /** The ETag of a successful PUT: the header when there is one, else asked for (RFC 4791 5.3.4). */
    private function etagOf(CalDavConnection $account, Response $response, string $href): ?string
    {
        $header = $response->header('ETag');
        if ($header !== '') {
            return $header;
        }

        try {
            return $this->client->etag($account, $href);
        } catch (Throwable) {
            return null;
        }
    }

    private function rejected(Response $response): CalDavException
    {
        $status = $response->status();
        $message = $status === 403
            ? __('statamic-booking::cp.caldav_forbidden')
            : __('statamic-booking::cp.caldav_http_error', ['status' => $status]);

        return new CalDavException($message, retryable: $status === 409 || $status === 412, status: $status);
    }

    /** @return array<string, string|null>|null */
    private function payloadFor(CalendarSubject $subject): ?array
    {
        $details = $subject->details('caldav');
        if ($details === null) {
            return null;
        }

        $requested = $details['tentative'];
        $start = $details['start'];
        $end = $details['end'];

        return [
            'uid' => self::uid($subject->key),
            'summary' => $details['summary'],
            'description' => $details['description'],
            'location' => $details['location'],
            'start' => $start->format('Ymd\THis\Z'),
            'end' => $end->format('Ymd\THis\Z'),
            'status' => $requested ? 'TENTATIVE' : 'CONFIRMED',
            'transp' => config('statamic-booking.native.caldav.mark_busy') ? 'OPAQUE' : 'TRANSPARENT',
        ];
    }

    /**
     * A calendar object resource (RFC 4791 4.1): one VEVENT, no METHOD, no attendees.
     *
     * @param  array<string, string|null>  $payload
     */
    private function render(array $payload): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Goldnead//Statamic Booking//EN',
            'CALSCALE:GREGORIAN',
            'BEGIN:VEVENT',
            'UID:'.Ics::escape((string) $payload['uid']),
            'DTSTAMP:'.CarbonImmutable::now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:'.$payload['start'],
            'DTEND:'.$payload['end'],
            'SUMMARY:'.Ics::escape((string) $payload['summary']),
            'DESCRIPTION:'.Ics::escape((string) $payload['description']),
        ];

        if ($payload['location'] !== null) {
            $lines[] = 'LOCATION:'.Ics::escape($payload['location']);
        }

        $lines[] = 'STATUS:'.$payload['status'];
        $lines[] = 'TRANSP:'.$payload['transp'];
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(Ics::fold(...), $lines))."\r\n";
    }

    /** The address of the calendar object resource: derived from the booking, so a retry meets the same one. */
    private function resourceUrl(string $calendarUrl, string $externalId): string
    {
        return rtrim($calendarUrl, '/').'/'.rawurlencode('booking-'.$externalId).'.ics';
    }

    /** @param  array<string, string|null>  $payload */
    private function hash(array $payload, CalDavCalendarEntry $target): string
    {
        return sha1((string) json_encode([$payload, $target->caldav_id, $target->url]));
    }

    private function sameCalendar(CalDavEvent $mapping, CalDavCalendarEntry $target): bool
    {
        return $mapping->caldav_id === $target->caldav_id && $mapping->calendar_url === $target->url;
    }

    public function recordError(CalDavConnection $account, string $message): void
    {
        $account->update(['write_error' => mb_substr($message, 0, 500), 'write_failed_at' => CarbonImmutable::now()]);
    }

    private function clearError(CalDavConnection $account): void
    {
        if ($account->write_error !== null) {
            $account->update(['write_error' => null, 'write_failed_at' => null]);
        }
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Illuminate\Support\Facades\Log;

/**
 * Makes the host's Google calendar show what the booking table says: one event
 * per own booking that stands, none for one that is cancelled, declined, expired
 * or still waiting for payment.
 *
 * It states the *wanted end result* and compares it with what was sent last
 * (`state_hash`), instead of replaying "created / moved / cancelled". That way
 * jobs may run late, twice or out of order and the calendar still ends up right,
 * and a retry after a half-finished attempt cannot create a second event: the
 * event id is derived from the booking (see {@see GoogleClient::eventId}).
 *
 * A rescheduled appointment is a new booking row (the old one is closed), so the
 * old event is deleted and a new one inserted, which is what the host sees as a move.
 */
class GoogleEventSync
{
    public function __construct(private readonly GoogleClient $client) {}

    /** @param  string  $externalId  The key of the event: a booking's `external_id`, `session-{id}` or `{external_id}#{host_id}`. */
    public function sync(string $externalId): void
    {
        $subject = CalendarSubject::resolve($externalId);
        // The event goes to the target of the subject's host: a host without one (a participant of a collective booking, say) has nothing to do.
        // A key whose booking is gone has no host of its own (the default host stands in): its event only has to go, from the
        // account that holds it, and the default host's account is neither written to nor cleared of an error because of it.
        $target = $subject->hostKnown ? GoogleCalendarEntry::target($subject->host) : null;
        if ($target === null) {
            // Nothing to write now. `statamic:booking:google` catches up once a target calendar is chosen. An event that
            // must go (cancelled session, closed booking) is taken out of the account that holds it, whoever the host is.
            if ($this->payloadFor($subject) === null) {
                $this->removePrevious($externalId);
            }

            return;
        }

        $connection = $target->account;
        $calendarId = $target->calendar_id;

        // The Meet link belongs to one booking: a session or a participant's event has none.
        $booking = $subject->conferenceBooking();
        $mapping = GoogleEvent::query()->where('booking_external_id', $externalId)->first();
        $payload = $this->payloadFor($subject);

        if ($payload === null) {
            // The event goes from the account that holds it, which after a change of host is not the current target's:
            // that account is the one that has just been shown to work, so its error is the one to clear.
            $holder = $mapping === null ? $connection : $this->remove($mapping, $connection);
            $this->clearError($holder ?? $connection);

            return;
        }

        $hash = $this->hash($payload, $target);

        if ($mapping !== null && ! $this->sameCalendar($mapping, $target)) {
            // The host chose another calendar: take the event out of the old one first.
            $this->remove($mapping, $connection, tolerant: true);
            $mapping = null;
        }

        // A Meet link is asked for in the same call that writes the event and is not part of the state hash:
        // once it is there, the event is not written again for it.
        $meetFor = $booking !== null && Conference::needsLink($booking, Conference::MEET) ? $booking : null;
        $needsMeet = $meetFor !== null;
        $conference = $needsMeet ? $this->meetRequest($externalId) : [];

        if ($mapping !== null && $mapping->state_hash === $hash) {
            if ($meetFor !== null) {
                $this->finishMeet($meetFor, $connection, $mapping->calendar_id, $mapping->google_event_id, [], sent: false);
            }

            return;
        }

        if ($mapping === null) {
            $eventId = GoogleClient::eventId($externalId);

            try {
                $event = $this->client->insertEvent($connection, $calendarId, ['id' => $eventId] + $payload + $conference, $needsMeet);
            } catch (GoogleException $e) {
                // 409: a previous attempt got through (or the host deleted that event in Google
                // and the id is still taken). Bringing the event to the wanted state fits the first case.
                if ($e->status !== 409) {
                    throw $e;
                }

                try {
                    $event = $this->client->patchEvent($connection, $calendarId, $eventId, $payload + $conference, $needsMeet);
                } catch (GoogleException $gone) {
                    // Deleted in Google: the id stays reserved, so the event goes in under a fresh one.
                    if (! in_array($gone->status, [404, 410], true)) {
                        throw $gone;
                    }

                    $eventId = GoogleClient::eventId($externalId, 1);
                    $event = $this->client->insertEvent($connection, $calendarId, ['id' => $eventId] + $payload + $conference, $needsMeet);
                }
            }

            GoogleEvent::query()->updateOrCreate(['booking_external_id' => $externalId], [
                'google_id' => $connection->id,
                'google_event_id' => $eventId,
                'calendar_id' => $calendarId,
                'state_hash' => $hash,
                'synced_at' => CarbonImmutable::now(),
            ]);
            if ($meetFor !== null) {
                $this->finishMeet($meetFor, $connection, $calendarId, $eventId, $event, sent: true);
            }
        } else {
            $event = [];
            $gone = false;
            try {
                $event = $this->client->patchEvent($connection, $mapping->calendar_id, $mapping->google_event_id, $payload + $conference, $needsMeet);
            } catch (GoogleException $e) {
                // The host removed the event in Google on purpose: do not put it back on every change.
                if (! in_array($e->status, [404, 410], true)) {
                    throw $e;
                }
                $gone = true;
            }

            $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);
            if ($meetFor !== null && ! $gone) {
                $this->finishMeet($meetFor, $connection, $mapping->calendar_id, $mapping->google_event_id, $event, sent: true);
            }
        }

        $this->clearError($connection);
    }

    /**
     * Google Meet through the event: `conferenceData.createRequest` with `conferenceSolutionKey.type = hangoutsMeet`
     * and the request parameter `conferenceDataVersion=1`. The `requestId` is derived from the booking: Google
     * ignores a request whose id matches the previous one, so a retry does not make a second conference.
     * https://developers.google.com/workspace/calendar/api/guides/create-events#conferencing
     * https://developers.google.com/workspace/calendar/api/v3/reference/events (createRequest.requestId)
     *
     * @return array<string, mixed>
     */
    private function meetRequest(string $externalId): array
    {
        return ['conferenceData' => ['createRequest' => [
            'requestId' => 'booking-'.$externalId,
            'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
        ]]];
    }

    /**
     * Reads the Meet link from Google's answer and writes the outcome onto the booking. The link comes from
     * `hangoutLink` or the `video` entry point; `createRequest.status.statusCode` is `pending` while Google is
     * still making it (read the event again then, the catch-up does) and `failure` when it cannot.
     *
     * @param  array<string, mixed>  $event  Google's answer to the call that wrote the event (empty: not known).
     */
    private function finishMeet(Booking $booking, GoogleConnection $connection, string $calendarId, string $eventId, array $event, bool $sent): void
    {
        if (! isset($event['conferenceData']) && ! isset($event['hangoutLink'])) {
            $event = $this->client->getEvent($connection, $calendarId, $eventId);
            if (! $sent && ! isset($event['conferenceData']) && ! isset($event['hangoutLink'])) {
                // The event exists without a conference (made while the booking was only requested).
                $event = $this->client->patchEvent($connection, $calendarId, $eventId, $this->meetRequest($booking->external_id), true);
            }
        }

        $link = is_string($event['hangoutLink'] ?? null) ? $event['hangoutLink'] : null;
        foreach ((array) ($event['conferenceData']['entryPoints'] ?? []) as $entry) {
            if ($link === null && ($entry['entryPointType'] ?? null) === 'video' && is_string($entry['uri'] ?? null)) {
                $link = $entry['uri'];
            }
        }
        $status = $event['conferenceData']['createRequest']['status']['statusCode'] ?? null;

        if ($link !== null) {
            Conference::record($booking, ['provider' => Conference::MEET, 'status' => 'ok', 'error' => null], $link);
        } elseif ($status === 'failure') {
            Conference::record($booking, ['provider' => Conference::MEET, 'status' => 'failed', 'error' => 'google_meet_failed']);
        } else {
            Conference::record($booking, ['provider' => Conference::MEET, 'status' => 'pending', 'error' => null]);
        }
    }

    /** Whether Google already shows this booking the way it should (no job needed). */
    public function isCurrent(CalendarSubject $subject, ?GoogleEvent $mapping, GoogleCalendarEntry $target): bool
    {
        $payload = $this->payloadFor($subject);

        if ($payload === null) {
            return $mapping === null;
        }

        $booking = $subject->conferenceBooking();

        return $mapping !== null
            && ($booking === null || ! Conference::needsLink($booking, Conference::MEET))
            && $this->sameCalendar($mapping, $target)
            && $mapping->state_hash === $this->hash($payload, $target);
    }

    private function sameCalendar(GoogleEvent $mapping, GoogleCalendarEntry $target): bool
    {
        return $mapping->google_id === $target->google_id && $mapping->calendar_id === $target->calendar_id;
    }

    /** @param  array<string, mixed>  $payload */
    private function hash(array $payload, GoogleCalendarEntry $target): string
    {
        return sha1((string) json_encode([$payload, $target->google_id, $target->calendar_id]));
    }

    public function removePrevious(string $externalId): void
    {
        $mapping = GoogleEvent::query()->where('booking_external_id', $externalId)->first();
        if ($mapping === null) {
            return;
        }

        // Alte Zuordnungen ohne Konto-ID gehören zum ursprünglich einzigen Konto.
        $owner = $mapping->google_id === null ? GoogleConnection::accounts()->first() : GoogleConnection::query()->find($mapping->google_id);
        if ($owner !== null) {
            try {
                $this->client->deleteEvent($owner, $mapping->calendar_id, $mapping->google_event_id);
            } catch (GoogleException $e) {
                // An account that needs a new sign-in or lost its rights will not recover by itself.
                // Keeping the mapping would retry every catch-up run for ever.
                if (! $e instanceof GoogleReauthRequired && ! in_array($e->status, [401, 403], true)) {
                    throw $e;
                }

                Log::warning('statamic-booking: an old Google event could not be removed any more and was left behind.', [
                    'booking_external_id' => $externalId,
                    'status' => $e->status,
                ]);
            }
        }

        $mapping->delete();
    }

    /**
     * Delete the event where it lives, which may be another account than the current target's.
     * With `$tolerant` (the target moved) an old account that cannot be reached any more must not
     * hold up the new event: the old one is left behind then, the way events stay after a disconnect.
     *
     * @return GoogleConnection|null The account the event was taken from (null: it has none any more).
     */
    private function remove(GoogleEvent $mapping, GoogleConnection $current, bool $tolerant = false): ?GoogleConnection
    {
        $owner = $mapping->google_id === null || $mapping->google_id === $current->id ? $current : GoogleConnection::query()->find($mapping->google_id);

        if ($owner !== null) {
            try {
                $this->client->deleteEvent($owner, $mapping->calendar_id, $mapping->google_event_id);
            } catch (GoogleException $e) {
                if (! $tolerant) {
                    throw $e;
                }

                report($e);
            }
        }

        $mapping->delete();

        return $owner;
    }

    /**
     * What the event looks like, or null when the booking gets none.
     *
     * Guests are never added as attendees: Google would send its own invitation next to
     * the booking mail, and the guest already has the .ics from there.
     *
     * @return array<string, mixed>|null
     */
    public function payload(Booking $booking): ?array
    {
        return $this->payloadFor(CalendarSubject::forBooking($booking));
    }

    /**
     * What the event of a subject (a booking, a group session or one participant of a collective booking) looks like.
     *
     * @return array<string, mixed>|null
     */
    public function payloadFor(CalendarSubject $subject): ?array
    {
        $details = $subject->details('google');
        if ($details === null) {
            return null;
        }

        $payload = [
            'summary' => $details['summary'],
            'description' => $details['description'],
            'start' => ['dateTime' => $details['start']->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $details['end']->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'status' => $details['tentative'] ? 'tentative' : 'confirmed',
            // Own bookings are authoritative in this addon; an event that blocked time in Google would
            // block the guest's own old slot while rescheduling. See config `native.google.mark_busy`.
            'transparency' => config('statamic-booking.native.google.mark_busy') ? 'opaque' : 'transparent',
            'guestsCanModify' => false,
            'extendedProperties' => ['private' => ['statamic_booking' => $subject->key]],
        ];

        if ($details['location'] !== null) {
            $payload['location'] = $details['location'];
        }

        return $payload;
    }

    private function clearError(GoogleConnection $connection): void
    {
        if ($connection->write_error !== null) {
            $connection->forceFill(['write_error' => null, 'write_failed_at' => null])->save();
        }
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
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

    public function sync(string $externalId): void
    {
        $target = GoogleCalendarEntry::target();
        if ($target === null) {
            // Nothing to do now. `statamic:booking:google` catches up once a target calendar is chosen.
            return;
        }

        $connection = $target->account;
        $calendarId = $target->calendar_id;

        $booking = Booking::query()->where('external_id', $externalId)->first();
        $mapping = GoogleEvent::query()->where('booking_external_id', $externalId)->first();
        $payload = $booking === null ? null : $this->payload($booking);

        if ($booking === null || $payload === null) {
            if ($mapping !== null) {
                $this->remove($mapping, $connection);
            }
            $this->clearError($connection);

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
        $needsMeet = Conference::needsLink($booking, Conference::MEET);
        $conference = $needsMeet ? $this->meetRequest($externalId) : [];

        if ($mapping !== null && $mapping->state_hash === $hash) {
            if ($needsMeet) {
                $this->finishMeet($booking, $connection, $mapping->calendar_id, $mapping->google_event_id, [], sent: false);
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
            if ($needsMeet) {
                $this->finishMeet($booking, $connection, $calendarId, $eventId, $event, sent: true);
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
            if ($needsMeet && ! $gone) {
                $this->finishMeet($booking, $connection, $mapping->calendar_id, $mapping->google_event_id, $event, sent: true);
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
    public function isCurrent(Booking $booking, ?GoogleEvent $mapping, GoogleCalendarEntry $target): bool
    {
        $payload = $this->payload($booking);

        if ($payload === null) {
            return $mapping === null;
        }

        return $mapping !== null
            && ! Conference::needsLink($booking, Conference::MEET)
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
     */
    private function remove(GoogleEvent $mapping, GoogleConnection $current, bool $tolerant = false): void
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
        $start = $booking->scheduled_at;
        $status = match ($booking->status) {
            Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED => 'confirmed',
            Booking::STATUS_REQUESTED => 'tentative',
            default => null,
        };

        if ($status === null || $start === null || ! $booking->isNative() || $booking->isCancelled()) {
            return null;
        }

        $details = (new BookingEventDetails)->forBooking($booking, $status === 'tentative', 'google');

        $payload = [
            'summary' => $details['summary'],
            'description' => $details['description'],
            'start' => ['dateTime' => $start->utc()->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $start->utc()->addMinutes($booking->duration_minutes ?? 0)->toIso8601ZuluString(), 'timeZone' => 'UTC'],
            'status' => $status,
            // Own bookings are authoritative in this addon; an event that blocked time in Google would
            // block the guest's own old slot while rescheduling. See config `native.google.mark_busy`.
            'transparency' => config('statamic-booking.native.google.mark_busy') ? 'opaque' : 'transparent',
            'guestsCanModify' => false,
            'extendedProperties' => ['private' => ['statamic_booking' => $booking->external_id]],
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

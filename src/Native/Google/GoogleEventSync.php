<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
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

        if ($payload === null) {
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

        if ($mapping !== null && $mapping->state_hash === $hash) {
            return;
        }

        if ($mapping === null) {
            $eventId = GoogleClient::eventId($externalId);

            try {
                $this->client->insertEvent($connection, $calendarId, ['id' => $eventId] + $payload);
            } catch (GoogleException $e) {
                // 409: a previous attempt got through (or the host deleted that event in Google
                // and the id is still taken). Bringing the event to the wanted state fits the first case.
                if ($e->status !== 409) {
                    throw $e;
                }

                try {
                    $this->client->patchEvent($connection, $calendarId, $eventId, $payload);
                } catch (GoogleException $gone) {
                    // Deleted in Google: the id stays reserved, so the event goes in under a fresh one.
                    if (! in_array($gone->status, [404, 410], true)) {
                        throw $gone;
                    }

                    $eventId = GoogleClient::eventId($externalId, 1);
                    $this->client->insertEvent($connection, $calendarId, ['id' => $eventId] + $payload);
                }
            }

            GoogleEvent::query()->updateOrCreate(['booking_external_id' => $externalId], [
                'google_id' => $connection->id,
                'google_event_id' => $eventId,
                'calendar_id' => $calendarId,
                'state_hash' => $hash,
                'synced_at' => CarbonImmutable::now(),
            ]);
        } else {
            try {
                $this->client->patchEvent($connection, $mapping->calendar_id, $mapping->google_event_id, $payload);
            } catch (GoogleException $e) {
                // The host removed the event in Google on purpose: do not put it back on every change.
                if (! in_array($e->status, [404, 410], true)) {
                    throw $e;
                }
            }

            $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);
        }

        $this->clearError($connection);
    }

    /** Whether Google already shows this booking the way it should (no job needed). */
    public function isCurrent(Booking $booking, ?GoogleEvent $mapping, GoogleCalendarEntry $target): bool
    {
        $payload = $this->payload($booking);

        if ($payload === null) {
            return $mapping === null;
        }

        return $mapping !== null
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

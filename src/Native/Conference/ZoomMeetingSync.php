<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Support\Facades\Log;

/**
 * Makes Zoom show what the booking table says: one meeting per booking that stands, none for one that is
 * cancelled, declined or expired. Like the calendar writers it states the wanted end result, so a job may run
 * late, twice or out of order.
 *
 * Idempotency: the meeting id is written to `meta.conference.id` right after Zoom answers, and a job finding an
 * id only updates (never creates). Zoom has no client supplied request id, so a lost create answer (timeout after
 * Zoom made the meeting) is covered differently: `meta.conference.creating_at` is written before the create call,
 * and a retry that finds this marker without an id looks the meeting up by its `agenda` (the booking id) in the
 * host's meeting list ({@see ZoomClient::findMeetingByAgenda()}, scope `meeting:read:list_meetings:admin`) and takes
 * it over; only when there is none, it creates one. Without that scope the lookup is skipped with a warning and a
 * duplicate is possible again (its `agenda` still names the booking, so it can be deleted by hand).
 *
 * A rescheduled appointment is a new booking row, whose `meta.conference` was taken over from the old row:
 * the same meeting is moved to the new time and the link stays the same.
 */
class ZoomMeetingSync
{
    public function __construct(private readonly ZoomClient $client) {}

    public function sync(string $externalId): void
    {
        $booking = Booking::query()->where('external_id', $externalId)->first();
        if ($booking === null) {
            return;
        }

        $state = Conference::state($booking);
        $zoomId = ($state['provider'] ?? null) === Conference::ZOOM && is_string($state['id'] ?? null) ? $state['id'] : null;

        if (Conference::wants($booking) !== Conference::ZOOM) {
            // Cancelled while a create answer was lost: the meeting that may exist is deleted too.
            if ($zoomId === null && ($state['provider'] ?? null) === Conference::ZOOM && isset($state['creating_at'])) {
                $found = $this->lookup($booking, 'statamic-booking:'.$booking->external_id);
                $zoomId = $found['id'] ?? null;
                if ($zoomId === null) {
                    Conference::record($booking, ['creating_at' => null]);
                }
            }
            if ($zoomId !== null) {
                $this->remove($booking, $zoomId);
            }

            return;
        }

        // Settled as failed (the host was told): only a mended setup, via the catch-up, starts it again.
        if ($zoomId === null && ($state['status'] ?? null) === 'failed') {
            return;
        }

        $body = self::body($booking);
        $hash = self::hash($body);
        $adopted = false;

        // An earlier run sent the create call and never saw the answer: the meeting may exist. Looked up by its
        // agenda before anything is created, so a lost answer does not become a second meeting.
        if ($zoomId === null && isset($state['creating_at'])) {
            $found = $this->lookup($booking, (string) $body['agenda']);
            if ($found !== null) {
                Conference::record($booking, ['provider' => Conference::ZOOM, 'id' => $found['id'], 'status' => 'ok', 'hash' => null, 'creating_at' => null, 'error' => null], $found['join_url']);
                $zoomId = $found['id'];
                $state['hash'] = null;
                $adopted = true;
            }
        }

        if ($zoomId !== null) {
            if (($state['hash'] ?? null) === $hash && filled($booking->meeting_url)) {
                return;
            }

            try {
                $this->client->updateMeeting($zoomId, $body);
                Conference::record($booking, ['status' => 'ok', 'hash' => $hash, 'error' => null]);
                if ($adopted) {
                    $this->calendarsFollow($booking);
                }

                return;
            } catch (ZoomException $e) {
                // Deleted in Zoom by hand: the booking is still wanted, so a new meeting is made.
                if ($e->status !== 404) {
                    throw $e;
                }
                $zoomId = null;
            }
        }

        // Written before the call: when the answer never comes back, a retry knows a meeting may exist.
        Conference::record($booking, ['provider' => Conference::ZOOM, 'creating_at' => now()->utc()->toIso8601String()]);

        try {
            $meeting = $this->client->createMeeting($body);
        } catch (ZoomException $e) {
            if ($e->status !== null && $e->status < 500 && $e->status !== 429) {
                // Zoom answered "no": nothing was made, the marker would only cause a pointless lookup.
                Conference::record($booking, ['creating_at' => null]);
            } else {
                Log::warning('statamic-booking: the answer to a Zoom create call was lost, a meeting may exist; the retry looks for it by its agenda.', [
                    'booking_external_id' => $booking->external_id,
                    'status' => $e->status,
                ]);
            }

            throw $e;
        }

        // At once, before anything else can fail: a retry must find this id.
        Conference::record($booking, ['provider' => Conference::ZOOM, 'id' => $meeting['id'], 'status' => 'ok', 'hash' => $hash, 'creating_at' => null, 'error' => null], $meeting['join_url']);
        $this->calendarsFollow($booking);
    }

    /**
     * The meeting an earlier, unanswered create call made, if there is one. A list that Zoom refuses for good
     * (the app lacks `meeting:read:list_meetings:admin`) is noted and a new meeting is made, as there is no other way
     * to know; a network or Zoom outage is thrown so the retry looks again.
     *
     * @return array{id: string, join_url: string}|null
     */
    private function lookup(Booking $booking, string $agenda): ?array
    {
        try {
            return $this->client->findMeetingByAgenda($agenda);
        } catch (ZoomException $e) {
            if ($e->retryable) {
                throw $e;
            }

            Log::warning('statamic-booking: the Zoom meeting list could not be read, a new meeting is made (add the scope meeting:read:list_meetings:admin).', [
                'booking_external_id' => $booking->external_id,
                'status' => $e->status,
            ]);

            return null;
        }
    }

    /** Whether Zoom already shows this booking the way it should (no job needed). */
    public static function isCurrent(Booking $booking): bool
    {
        $state = Conference::state($booking);
        $hasMeeting = ($state['provider'] ?? null) === Conference::ZOOM && is_string($state['id'] ?? null);

        if (Conference::wants($booking) !== Conference::ZOOM) {
            return ! $hasMeeting && ! (($state['provider'] ?? null) === Conference::ZOOM && isset($state['creating_at']));
        }

        if (! $hasMeeting && ($state['status'] ?? null) === 'failed') {
            return true;
        }

        return $hasMeeting && filled($booking->meeting_url) && ($state['hash'] ?? null) === self::hash(self::body($booking));
    }

    /** @return array<string, mixed> */
    public static function body(Booking $booking): array
    {
        $type = $booking->snapshot();
        $title = $type !== null ? $type->title : __('statamic-booking::native.google_event_fallback', [], Language::forBooking($booking));
        $name = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', (string) $booking->name));
        $start = $booking->scheduled_at?->utc();

        // No e-mail address of the guest: a meeting shows its topic to everyone who gets the link.
        return [
            'topic' => mb_substr($name === '' ? $title : $title.' · '.$name, 0, 200),
            'type' => 2,
            'start_time' => $start?->format('Y-m-d\TH:i:s\Z'),
            'duration' => max(1, min(1440, (int) $booking->duration_minutes)),
            'timezone' => 'UTC',
            'agenda' => 'statamic-booking:'.$booking->external_id,
            'settings' => [
                'waiting_room' => (bool) config('statamic-booking.native.zoom.waiting_room', true),
                'join_before_host' => (bool) config('statamic-booking.native.zoom.join_before_host', false),
                'approval_type' => 2,
            ],
        ];
    }

    /** @param array<string, mixed> $body */
    private static function hash(array $body): string
    {
        return sha1((string) json_encode($body));
    }

    private function remove(Booking $booking, string $zoomId): void
    {
        try {
            $this->client->deleteMeeting($zoomId);
        } catch (ZoomException $e) {
            // A rejected call (the app lost its right) will not recover by itself: it is noted once and the
            // meeting is left behind, instead of a job that cannot finish. A network or Zoom outage is retried.
            if ($e->retryable) {
                throw $e;
            }

            Log::warning('statamic-booking: a Zoom meeting could not be deleted and was left behind.', [
                'booking_external_id' => $booking->external_id,
                'status' => $e->status,
            ]);
            Conference::record($booking, ['status' => 'deleted', 'id' => null, 'hash' => null, 'creating_at' => null, 'error' => 'zoom_cleanup_failed'], clearLink: true);

            return;
        }

        Conference::record($booking, ['status' => 'deleted', 'id' => null, 'hash' => null, 'creating_at' => null, 'error' => null], clearLink: true);
    }

    private function calendarsFollow(Booking $booking): void
    {
        // The calendar events carry the link: they are written again, unless the immediate attempt is running
        // (the booking's own calendar job follows it anyway).
        if (! Conference::$inline) {
            ExternalCalendars::booking($booking);
        }
    }
}

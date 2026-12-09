<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Goldnead\StatamicBooking\Support\Language;

class BookingEventDetails
{
    /**
     * @param  bool  $conferenceHere  Whether this entry carries the booking's own Meet/Teams join entry. The entries of the other
     *                                participants of a collective booking do not, so the link stays in their location.
     * @return array{summary: string, description: string, location: string|null}
     */
    public function forBooking(Booking $booking, bool $requested, string $provider = 'google', bool $conferenceHere = true): array
    {
        // A shared calendar shows the description to everyone who can read it: whether the guest's address
        // goes in is a decision per provider (`native.<provider>.include_guest_email`).
        $withEmail = (bool) config('statamic-booking.native.'.$provider.'.include_guest_email', $provider !== 'caldav');

        // Der Snapshot haelt Titel, Ort und Fragen so, wie der Gast sie gebucht hat.
        $type = $booking->snapshot();
        // The entry says what the guest booked, in the language of the booking (a sync job runs in whatever locale the worker has).
        $language = Language::forBooking($booking);
        $title = $type !== null ? $type->title : __('statamic-booking::native.google_event_fallback', [], $language);
        $summary = __('statamic-booking::native.google_event_summary', ['title' => $title, 'name' => $this->line((string) $booking->name)], $language);
        if ($requested) {
            $summary = __('statamic-booking::native.google_event_requested', [], $language).' '.$summary;
        }

        $location = $booking->meeting_url ?? ($type !== null && $type->location_type !== 'link' ? $type->location_value : null);
        // Google shows its own Meet entry and Outlook its Teams join button: the link is not copied into the location again.
        if ($conferenceHere && ($booking->meeting_url ?? '') !== '' && match (Conference::provider($booking)) {
            Conference::MEET => $provider === 'google',
            Conference::TEAMS => $provider === 'microsoft',
            default => false,
        }) {
            $location = null;
        }

        $description = [$withEmail
            ? __('statamic-booking::native.google_event_guest', ['name' => $this->line((string) $booking->name), 'email' => $this->line((string) $booking->email)], $language)
            : __('statamic-booking::native.google_event_guest_without_email', ['name' => $this->line((string) $booking->name)], $language)];
        foreach (TypeSnapshot::answers($booking) as $answer) {
            $text = $this->line(TypeSnapshot::answerText($answer['value'], $language));
            if ($text !== '') {
                $description[] = $this->line($answer['label']).': '.mb_substr($text, 0, 500);
            }
        }

        return [
            'summary' => mb_substr($summary, 0, 250),
            'description' => implode("\n", $description),
            'location' => $location === null || $location === '' ? null : mb_substr($location, 0, 1000),
        ];
    }

    /**
     * The one entry of a group session: the title with the seats taken, the guests' names (never their addresses,
     * the calendar may be shared) and the place of the type. No Meet, Teams or Zoom: they belong to one booking.
     *
     * @param  iterable<Booking>  $guests  The bookings that sit in the session (confirmed or requested).
     * @return array{summary: string, description: string, location: string|null}
     */
    public function forSession(GroupSession $session, iterable $guests): array
    {
        $guests = collect($guests)->values();
        $first = $guests->first();
        $type = $first?->snapshot($session->eventType) ?? $session->eventType;
        $language = $first !== null ? Language::forBooking($first) : null;
        $requestedOnly = $guests->isNotEmpty() && $guests->every(fn (Booking $guest) => $guest->status === Booking::STATUS_REQUESTED);

        $title = $type !== null ? $type->title : __('statamic-booking::native.google_event_fallback', [], $language);
        $summary = __('statamic-booking::native.group_event_summary', ['title' => $title, 'taken' => $guests->count(), 'capacity' => $session->capacity], $language);
        if ($requestedOnly) {
            $summary = __('statamic-booking::native.google_event_requested', [], $language).' '.$summary;
        }

        $description = [__('statamic-booking::native.group_event_guests', ['count' => $guests->count()], $language)];
        foreach ($guests as $guest) {
            $description[] = $this->line((string) $guest->name);
        }

        return [
            'summary' => mb_substr($summary, 0, 250),
            'description' => implode("\n", $description),
            'location' => $this->typeLocation($type),
        ];
    }

    /** The place of a type, as a booking would carry it, without a generated conference (Meet, Teams, Zoom are per booking). */
    private function typeLocation(?EventType $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $location = $type->location_type === 'link'
            ? (in_array($type->conference_provider, Conference::API, true) ? null : $type->location_value)
            : $type->location_value;

        return $location === null || $location === '' ? null : mb_substr($location, 0, 1000);
    }

    private function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Goldnead\StatamicBooking\Support\Language;

class BookingEventDetails
{
    /** @return array{summary: string, description: string, location: string|null} */
    public function forBooking(Booking $booking, bool $requested, string $provider = 'google'): array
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
        if (($booking->meeting_url ?? '') !== '' && match (Conference::provider($booking)) {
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

    private function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Calendars;

use Goldnead\StatamicBooking\Models\Booking;

class BookingEventDetails
{
    /** @return array{summary: string, description: string, location: string|null} */
    public function forBooking(Booking $booking, bool $requested, string $provider = 'google'): array
    {
        // A shared calendar shows the description to everyone who can read it: whether the guest's address
        // goes in is a decision per provider (`native.<provider>.include_guest_email`).
        $withEmail = (bool) config('statamic-booking.native.'.$provider.'.include_guest_email', $provider !== 'caldav');

        $type = $booking->eventType;
        $title = $type !== null ? $type->title : __('statamic-booking::native.google_event_fallback');
        $summary = __('statamic-booking::native.google_event_summary', ['title' => $title, 'name' => $this->line((string) $booking->name)]);
        if ($requested) {
            $summary = __('statamic-booking::native.google_event_requested').' '.$summary;
        }

        $location = $booking->meeting_url ?? ($type !== null && $type->location_type !== 'link' ? $type->location_value : null);

        $description = [$withEmail
            ? __('statamic-booking::native.google_event_guest', ['name' => $this->line((string) $booking->name), 'email' => $this->line((string) $booking->email)])
            : __('statamic-booking::native.google_event_guest_without_email', ['name' => $this->line((string) $booking->name)])];
        foreach ((array) ($booking->meta['answers'] ?? []) as $key => $answer) {
            if (is_scalar($answer) && (string) $answer !== '') {
                $description[] = $this->line((string) $key).': '.mb_substr($this->line((string) $answer), 0, 500);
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

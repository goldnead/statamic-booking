<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

/** To the host: the video meeting of a booking could not be made, so the guest has no link. */
class ConferenceFailedMail extends BookingMail
{
    public readonly string $reason;

    public function __construct(Booking $booking, EventType $type)
    {
        parent::__construct($booking, $type);

        $error = (string) ($booking->meta['conference']['error'] ?? '');
        $key = 'statamic-booking::native.conference_error_'.$error;
        // Made here, not in build(): the host reads the mail in the language of the booking, like the guest.
        $this->reason = $error !== '' && __($key, [], $this->language) !== $key
            ? __($key, [], $this->language)
            : __('statamic-booking::native.conference_error_generic', [], $this->language);
    }

    public function build(): self
    {
        return $this->subject(__('statamic-booking::native.conference_failed_subject', ['title' => $this->title]))
            ->markdown('statamic-booking::mail.conference-failed');
    }
}

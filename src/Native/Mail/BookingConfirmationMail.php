<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

class BookingConfirmationMail extends BookingMail
{
    public function __construct(Booking $booking, EventType $type, ?string $host, public readonly ?string $manageUrl)
    {
        parent::__construct($booking, $type);

        if ($booking->status !== Booking::STATUS_REQUESTED) {
            $this->calendar($booking, $type, $host);
        }
    }

    public function build(): self
    {
        $key = $this->bookingStatus === Booking::STATUS_REQUESTED ? 'requested' : 'confirmed';
        if ($this->calendarData !== null) {
            $this->calendarMime('REQUEST');
        }

        return $this->template($key, __('statamic-booking::native.'.$key, ['title' => $this->title]), 'statamic-booking::mail.confirmation', $this->manageUrl);
    }
}

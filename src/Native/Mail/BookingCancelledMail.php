<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

class BookingCancelledMail extends BookingMail
{
    public function __construct(Booking $booking, EventType $type, ?string $host, public readonly bool $refundDue = false)
    {
        parent::__construct($booking, $type);
        $this->calendar($booking, $type, $host, true);
    }

    public function build(): self
    {
        $this->calendarMime('CANCEL');

        return $this->template(
            'cancelled',
            __('statamic-booking::native.'.$this->bookingStatus.'_mail', ['title' => $this->title]),
            'statamic-booking::mail.cancelled',
            notice: $this->refundDue ? __('statamic-booking::native.refund_due') : null,
        );
    }
}

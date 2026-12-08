<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

class BookingCancelledMail extends BookingMail
{
    public bool $guestRefundDue = false;

    public function __construct(
        Booking $booking,
        EventType $type,
        ?string $host,
        public readonly bool $refundDue = false,
        bool $guestRefundDue = false,
    ) {
        parent::__construct($booking, $type);
        $this->guestRefundDue = $guestRefundDue;
        $this->calendar($booking, $type, $host, true);
    }

    public function build(): self
    {
        $this->calendarMime('CANCEL');

        $notice = match (true) {
            $this->refundDue => __('statamic-booking::native.refund_due'),
            $this->guestRefundDue => __('statamic-booking::native.refund_guest'),
            default => null,
        };

        return $this->template(
            'cancelled',
            __('statamic-booking::native.'.$this->bookingStatus.'_mail', ['title' => $this->title]),
            'statamic-booking::mail.cancelled',
            notice: $notice,
        );
    }
}

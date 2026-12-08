<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Mail\Mailables\Content;

class BookingCancelledMail extends BookingMail
{
    public function __construct(Booking $booking, EventType $type, ?string $host)
    {
        parent::__construct($booking, $type);
        $this->calendar($booking, $type, $host, true);
    }

    public function build(): self
    {
        $this->calendarMime('CANCEL');

        return $this->subject(__('statamic-booking::native.'.$this->bookingStatus.'_mail', ['title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'statamic-booking::mail.cancelled');
    }
}

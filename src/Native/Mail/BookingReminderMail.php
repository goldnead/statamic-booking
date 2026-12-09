<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Illuminate\Mail\Mailables\Content;

class BookingReminderMail extends BookingMail
{
    public readonly ?string $meetingUrl;

    public readonly ?string $locationLabel;

    public function __construct(Booking $booking, EventType $type)
    {
        parent::__construct($booking, $type);

        $type = $booking->snapshot($type) ?? $type;
        $this->meetingUrl = $booking->meeting_url ?? ($type->location_type === 'link' && Conference::provider($booking) === null ? $type->location_value : null);
        $this->locationLabel = $type->location_type === 'link' ? null : $type->location_value;
    }

    public function build(): self
    {
        return $this->subject(__('statamic-booking::native.reminder_subject', ['title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'statamic-booking::mail.reminder');
    }
}

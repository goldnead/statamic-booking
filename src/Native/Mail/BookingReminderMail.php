<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;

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
        return $this->template(
            'reminder',
            __('statamic-booking::native.reminder_subject', ['title' => $this->title]),
            'statamic-booking::mail.reminder',
            variables: ['meeting_url' => $this->meetingUrl],
        );
    }
}

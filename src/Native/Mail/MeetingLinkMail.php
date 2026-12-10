<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;

/**
 * "Your meeting link": sent to the guest when the link of a video meeting arrives after the confirmation went out.
 * The attached calendar file has the same UID as the confirmation and a higher SEQUENCE, so the guest's calendar
 * updates the appointment instead of adding a second one.
 */
class MeetingLinkMail extends BookingMail
{
    public readonly ?string $meetingUrl;

    public function __construct(Booking $booking, EventType $type, ?string $host)
    {
        parent::__construct($booking, $type);

        $this->meetingUrl = $booking->meeting_url;
        $this->calendar($booking, $type, $host, sequence: Conference::sequence($booking));
    }

    public function build(): self
    {
        $this->calendarMime('REQUEST');

        return $this->template(
            'meeting-link',
            __('statamic-booking::native.meeting_link_subject', ['title' => $this->title]),
            'statamic-booking::mail.meeting-link',
            variables: ['meeting_url' => $this->meetingUrl],
        );
    }
}

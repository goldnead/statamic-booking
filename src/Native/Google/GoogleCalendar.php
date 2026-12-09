<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;

class GoogleCalendar
{
    public static function booking(Booking $booking): void
    {
        ExternalCalendars::booking($booking);
    }
}

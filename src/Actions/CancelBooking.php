<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;

class CancelBooking extends BookingStatusAction
{
    protected static $handle = 'statamic_booking_cancel_booking';

    protected $icon = 'x';

    protected const LABEL = 'cancel_booking';

    protected const STATUSES = [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED];

    protected $dangerous = true;

    protected function transition(BookingService $service, Booking $booking): void
    {
        $service->cancelByHost($booking);
    }
}

<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;

class RejectBooking extends BookingStatusAction
{
    protected static $handle = 'statamic_booking_reject_booking';

    protected $icon = 'x';

    protected const LABEL = 'reject_booking';

    protected const STATUSES = [Booking::STATUS_REQUESTED];

    protected $dangerous = true;

    protected function transition(BookingService $service, Booking $booking): void
    {
        $service->reject($booking);
    }
}

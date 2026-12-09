<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;

class ConfirmBooking extends BookingStatusAction
{
    protected static $handle = 'statamic_booking_confirm_booking';

    protected $icon = 'checkmark';

    protected const LABEL = 'confirm_booking';

    protected const STATUSES = [Booking::STATUS_REQUESTED];

    protected function transition(BookingService $service, Booking $booking): void
    {
        $service->confirm($booking);
    }
}

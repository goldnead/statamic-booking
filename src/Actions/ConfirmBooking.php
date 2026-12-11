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

    public function run($items, $values): void
    {
        app(BookingService::class)->confirm($items->first());
    }
}

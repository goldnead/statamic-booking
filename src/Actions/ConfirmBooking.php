<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ConfirmBooking extends BookingStatusAction
{
    protected static $handle = 'statamic_booking_confirm_booking';

    protected $icon = 'checkmark';

    protected const LABEL = 'confirm_booking';

    protected const STATUSES = [Booking::STATUS_REQUESTED];

    public function run($items, $values): void
    {
        try {
            app(BookingService::class)->confirm($items->first());
        } catch (ValidationException $e) {
            // Statamic renders exceptions from run() as an unsuccessful action toast.
            throw new RuntimeException($e->getMessage(), previous: $e);
        }
    }
}

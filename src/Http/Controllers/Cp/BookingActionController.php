<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Actions\CancelBooking;
use Goldnead\StatamicBooking\Actions\ConfirmBooking;
use Goldnead\StatamicBooking\Actions\RejectBooking;
use Goldnead\StatamicBooking\Models\Booking;

class BookingActionController extends ListingActionController
{
    protected function model(): Booking
    {
        return new Booking;
    }

    protected function actions(): array
    {
        return [ConfirmBooking::class, RejectBooking::class, CancelBooking::class];
    }
}

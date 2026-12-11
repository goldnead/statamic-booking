<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Actions\CancelBooking;
use Goldnead\StatamicBooking\Actions\ConfirmBooking;
use Goldnead\StatamicBooking\Actions\ProposeBooking;
use Goldnead\StatamicBooking\Actions\RejectBooking;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingActionController extends ListingActionController
{
    protected function model(): Booking
    {
        return new Booking;
    }

    protected function actions(): array
    {
        return [ConfirmBooking::class, RejectBooking::class, ProposeBooking::class, CancelBooking::class];
    }

    public function proposalSlots(Request $request, int $booking, BookingService $bookings, SlotFinder $slots): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $record = Booking::query()->findOrFail($booking);
        $type = $bookings->proposalType($record);
        abort_if($type === null, 404);
        $day = CarbonImmutable::parse($data['date'], $type->hostTimezone());

        $starts = collect($slots->slots($type, $day, $day, ignore: $record))
            ->pluck('start')
            ->reject(fn (CarbonImmutable $start) => $start->equalTo($record->scheduled_at))
            ->map(fn (CarbonImmutable $start) => $start->toIso8601ZuluString())
            ->values();

        return response()->json(['slots' => $starts]);
    }
}

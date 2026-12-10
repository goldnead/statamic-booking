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

    protected function fieldItems(): array
    {
        return [
            'reason' => [
                'type' => 'textarea',
                'display' => __('statamic-booking::cp.cancel_reason'),
                'instructions' => __('statamic-booking::cp.cancel_reason_instructions'),
                'validate' => ['nullable', 'string', 'max:500'],
            ],
        ];
    }

    public function run($items, $values): void
    {
        $reason = $values['reason'] ?? null;
        $this->transition(app(BookingService::class), $items->first(), is_string($reason) ? $reason : null);
    }

    protected function transition(BookingService $service, Booking $booking, ?string $reason = null): void
    {
        $service->cancelByHost($booking, $reason);
    }
}

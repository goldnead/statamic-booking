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
        $service->reject($booking, $reason);
    }
}

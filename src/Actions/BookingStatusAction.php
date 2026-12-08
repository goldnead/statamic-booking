<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;
use Statamic\Actions\Action;

abstract class BookingStatusAction extends Action
{
    protected const LABEL = '';

    protected const STATUSES = [];

    public static function title(): string
    {
        return __('statamic-booking::cp.'.static::LABEL);
    }

    public function buttonText(): string
    {
        return static::title();
    }

    public function confirmationText(): string
    {
        return __('statamic-booking::cp.'.static::LABEL.'_confirm');
    }

    public function visibleTo($item): bool
    {
        return $item instanceof Booking && $item->isNative() && ! $item->isCancelled()
            && in_array($item->status, static::STATUSES, true);
    }

    public function authorize($user, $item): bool
    {
        return $user->can('access bookings utility') && $user->can('manage bookings') && $this->visibleTo($item);
    }

    public function run($items, $values): void
    {
        $this->transition(app(BookingService::class), $items->first());
    }

    abstract protected function transition(BookingService $service, Booking $booking): void;
}

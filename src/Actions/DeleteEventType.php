<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Statamic\Actions\Action;

class DeleteEventType extends Action
{
    protected static $handle = 'statamic_booking_delete_event_type';

    protected $icon = 'trash';

    protected $dangerous = true;

    public static function title(): string
    {
        return __('statamic-booking::cp.delete_event_type');
    }

    public function buttonText(): string
    {
        return static::title();
    }

    public function confirmationText(): string
    {
        return __('statamic-booking::cp.delete_event_type_confirm');
    }

    public function visibleTo($item): bool
    {
        return $item instanceof EventType;
    }

    public function authorize($user, $item): bool
    {
        return $user->can('manage booking setup') && $this->visibleTo($item);
    }

    public function run($items, $values): void
    {
        Schedule::ensureLockRow();
        DB::transaction(function () use ($items): void {
            Schedule::lockCurrent();
            $type = $items->first();
            if ($type->bookings()->exists()) {
                throw new RuntimeException(__('statamic-booking::cp.event_type_has_bookings'));
            }
            $type->delete();
        });
    }
}

<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Feed;
use Statamic\Actions\Action;

class DeleteCalendarFeed extends Action
{
    protected static $handle = 'statamic_booking_delete_calendar_feed';

    protected $icon = 'trash';

    protected $dangerous = true;

    public static function title(): string
    {
        return __('statamic-booking::cp.delete_calendar');
    }

    public function buttonText(): string
    {
        return static::title();
    }

    public function confirmationText(): string
    {
        return __('statamic-booking::cp.delete_calendar_confirm');
    }

    public function visibleTo($item): bool
    {
        return $item instanceof Feed;
    }

    public function authorize($user, $item): bool
    {
        return $user->can('manage booking setup') && $this->visibleTo($item);
    }

    public function run($items, $values): void
    {
        $items->first()->delete();
    }
}

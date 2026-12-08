<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use RuntimeException;
use Statamic\Actions\Action;

class RefreshCalendarFeed extends Action
{
    protected static $handle = 'statamic_booking_refresh_calendar_feed';

    protected $icon = 'sync';

    protected $confirm = false;

    public static function title(): string
    {
        return __('statamic-booking::cp.refresh_calendar');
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
        abort_unless($items->count() === 1, 422);
        $feed = $items->first();
        try {
            app(FeedFetcher::class)->refresh($feed);
        } catch (\Exception $exception) {
            // Database exceptions may include bound values. Keep the error shown by the action generic,
            // and report only the class, so neither the screen nor the log carries the address.
            report(new RuntimeException('Calendar feed '.$feed->id.' refresh failed ('.$exception::class.').'));

            throw new RuntimeException(__('statamic-booking::cp.refresh_failed'));
        }

        if ($feed->last_error !== null) {
            throw new RuntimeException(__('statamic-booking::cp.refresh_failed'));
        }
    }

    public function visibleToBulk($items): bool
    {
        return false;
    }
}

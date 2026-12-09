<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Actions\DeleteCalendarFeed;
use Goldnead\StatamicBooking\Actions\DeleteEventType;
use Goldnead\StatamicBooking\Actions\DeleteHost;
use Goldnead\StatamicBooking\Actions\RefreshCalendarFeed;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Host;
use Illuminate\Database\Eloquent\Model;

class SetupActionController extends ListingActionController
{
    protected function model(): Model
    {
        return match (true) {
            request()->routeIs('statamic.cp.booking.event-types.*') => new EventType,
            request()->routeIs('statamic.cp.booking.hosts.*') => new Host,
            default => new Feed,
        };
    }

    protected function actions(): array
    {
        return match (true) {
            $this->model() instanceof EventType => [DeleteEventType::class],
            $this->model() instanceof Host => [DeleteHost::class],
            default => [RefreshCalendarFeed::class, DeleteCalendarFeed::class],
        };
    }
}

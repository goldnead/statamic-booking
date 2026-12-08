<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Actions\DeleteCalendarFeed;
use Goldnead\StatamicBooking\Actions\DeleteEventType;
use Goldnead\StatamicBooking\Actions\RefreshCalendarFeed;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Illuminate\Database\Eloquent\Model;

class SetupActionController extends ListingActionController
{
    protected function model(): Model
    {
        return request()->routeIs('statamic.cp.booking.event-types.*') ? new EventType : new Feed;
    }

    protected function actions(): array
    {
        return $this->model() instanceof EventType ? [DeleteEventType::class] : [RefreshCalendarFeed::class, DeleteCalendarFeed::class];
    }
}

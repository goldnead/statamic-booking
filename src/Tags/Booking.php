<?php

namespace Goldnead\StatamicBooking\Tags;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\Site;
use Statamic\Tags\Tags;

class Booking extends Tags
{
    protected static $handle = 'booking';

    public function picker(): string
    {
        $handle = (string) $this->params->get('type', '');
        $event = $handle ? EventType::query()->where('handle', $handle)->where('active', true)->first() : null;

        if ($event === null) {
            $key = 'statamic-booking.invalid-picker-type.'.$handle;
            $attributes = request()->attributes;
            if (! $attributes->has($key)) {
                $attributes->set($key, true);
                Log::warning('statamic-booking: missing, unknown or inactive picker event type.', ['type' => $handle]);
            }

            return '';
        }

        $days = max(1, min(42, (int) $this->params->get('days', 14)));
        $locale = str_replace('_', '-', (string) $this->params->get('locale', Site::current()->locale()));
        $language = strtolower(explode('-', $locale)[0]);
        $timezone = Schedule::current()->timezone;
        $first = CarbonImmutable::today($timezone);
        $last = $first->addDays($days - 1);
        $limit = $first->addDays($event->max_days_ahead);
        $slots = [];

        foreach (app(SlotFinder::class)->slots($event, $first, $last) as $slot) {
            $local = $slot['start']->setTimezone($timezone)->locale($locale);
            $slots[$local->toDateString()]['day'] = $local->isoFormat('LL');
            $slots[$local->toDateString()]['times'][$slot['start']->toIso8601ZuluString()] = $local->isoFormat('LT');
        }

        // Nothing is free because a calendar feed does not load, not because the host is booked out.
        $unavailable = $slots === [] && FeedHealth::anyBlocking();

        return view('statamic-booking::picker', compact(
            'event', 'days', 'locale', 'language', 'timezone', 'first', 'last', 'limit', 'slots', 'unavailable'
        ) + [
            'class' => (string) $this->params->get('class', ''),
            'css' => PickerAssetController::url('picker.css'),
            'js' => PickerAssetController::url('picker.js'),
        ])->render();
    }
}

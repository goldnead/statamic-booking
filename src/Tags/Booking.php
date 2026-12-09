<?php

namespace Goldnead\StatamicBooking\Tags;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Picker;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\Site;
use Statamic\Tags\Tags;

class Booking extends Tags
{
    protected static $handle = 'booking';

    public function calendar(): string
    {
        $handle = (string) $this->params->get('type', '');
        $event = $handle ? EventType::query()->where('handle', $handle)->where('active', true)->first() : null;

        if ($event === null) {
            $key = 'statamic-booking.invalid-calendar-type.'.$handle;
            $attributes = request()->attributes;
            if (! $attributes->has($key)) {
                $attributes->set($key, true);
                Log::warning('statamic-booking: missing, unknown or inactive calendar event type.', ['type' => $handle]);
            }

            return '';
        }

        $locale = $this->locale($event);
        $language = strtolower(explode('-', $locale)[0]);
        $selection = app(Picker::class)->selection($event, $this->requestedDuration($event));
        $timezone = Schedule::current()->timezone;
        $today = CarbonImmutable::today($timezone);
        $limit = $today->addDays($event->max_days_ahead);
        $currentMonth = $today->format('Y-m');
        $lastMonth = $limit->format('Y-m');
        // The fixed-width month strings compare in chronological order.
        $months = [request()->query('booking_month'), $this->params->get('month'), $currentMonth];
        foreach ($months as $month) {
            if (is_string($month) && preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)
                && $month >= $currentMonth && $month <= $lastMonth) {
                break;
            }
        }
        $first = CarbonImmutable::parse($month.'-01', $timezone)->locale($locale);
        $last = $first->endOfMonth()->startOfDay();
        $weekStart = in_array($this->params->get('first_weekday'), [7, '7'], true) ? 0 : 1;
        $gridStart = $first->startOfWeek($weekStart);
        $gridEnd = $last->endOfWeek(($weekStart + 6) % 7)->startOfDay();
        $slots = [];
        foreach (app(SlotFinder::class)->slots($selection, $first, $last) as $slot) {
            $local = $slot['start']->setTimezone($timezone)->locale($locale);
            $slots[$local->toDateString()][$slot['start']->toIso8601ZuluString()] = $local->isoFormat('LT');
        }

        $requestedDay = request()->query('booking_day');
        $selected = is_string($requestedDay) && isset($slots[$requestedDay]) ? $requestedDay : null;
        if ($selected === null && $month === $currentMonth) {
            $selected = array_key_first($slots);
        }

        return view('statamic-booking::calendar', compact(
            'event', 'selection', 'locale', 'language', 'timezone', 'today', 'currentMonth', 'lastMonth',
            'month', 'first', 'gridStart', 'gridEnd', 'weekStart', 'slots', 'selected',
        ) + [
            'class' => (string) $this->params->get('class', ''),
            'css' => PickerAssetController::url('calendar.css'),
            'js' => PickerAssetController::url('calendar.js'),
            'unavailable' => $slots === [] && FeedHealth::anyBlocking(),
        ])->render();
    }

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

        return view('statamic-booking::picker', app(Picker::class)->data(
            $event,
            $this->locale($event),
            (int) $this->params->get('days', 14),
            duration: $this->requestedDuration($event),
        ) + ['class' => (string) $this->params->get('class', '')])->render();
    }

    /**
     * The language of the form: the `locale` parameter of the tag wins, then the language of the event type,
     * then the locale of the current site. The form posts it back, so the booking keeps it.
     */
    private function locale(EventType $event): string
    {
        $locale = $this->params->get('locale') ?? Language::normalize($event->language) ?? Site::current()->locale();

        return str_replace('_', '-', (string) $locale);
    }

    private function requestedDuration(EventType $event): mixed
    {
        $type = request()->query('booking_type');
        $previousType = old('_booking_type');
        $duration = $previousType === $event->handle ? old('duration') : null;

        return $duration ?? ($type === $event->handle ? request()->query('booking_duration') : null);
    }
}

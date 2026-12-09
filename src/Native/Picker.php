<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Validation\ValidationException;

class Picker
{
    public function __construct(private readonly SlotFinder $finder) {}

    /** @return array<string, mixed> */
    public function data(EventType $event, string $locale, int $days = 14, mixed $month = null, mixed $duration = null): array
    {
        $selection = $this->selection($event, $duration);
        $days = max(1, min(42, $days));
        $locale = str_replace('_', '-', $locale);
        $language = strtolower(explode('-', $locale)[0]);
        $timezone = Schedule::current()->timezone;
        $today = CarbonImmutable::today($timezone);
        $limit = $today->addDays($event->max_days_ahead);
        $first = $today;
        $last = $first->addDays($days - 1);
        if ($month !== null) {
            $current = $today->format('Y-m');
            if (is_string($month) && preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month)
                && $month >= $current && $month <= $limit->format('Y-m')) {
                $first = CarbonImmutable::parse($month.'-01', $timezone)->max($today);
            }
            $last = $first->endOfMonth()->startOfDay();
            $days = (int) $first->diffInDays($last) + 1;
        }
        $slots = [];

        foreach ($this->finder->slots($selection, $first, $last) as $slot) {
            $local = $slot['start']->setTimezone($timezone)->locale($locale);
            $slots[$local->toDateString()]['day'] = $local->isoFormat('LL');
            $slots[$local->toDateString()]['times'][$slot['start']->toIso8601ZuluString()] = $local->isoFormat('LT');
        }

        $unavailable = $slots === [] && FeedHealth::anyBlocking();

        return compact('event', 'selection', 'days', 'locale', 'language', 'timezone', 'today', 'first', 'last', 'limit', 'slots', 'unavailable') + [
            'css' => PickerAssetController::url('picker.css'),
            'js' => PickerAssetController::url('picker.js'),
        ];
    }

    /** Die Terminart mit gewaehlter Dauer; eine unbekannte Dauer faellt auf die Standardart zurueck. */
    public function selection(EventType $event, mixed $duration): EventType
    {
        try {
            return $event->forDuration($duration);
        } catch (ValidationException) {
            return $event;
        }
    }
}

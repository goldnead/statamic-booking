<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\EventType;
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
        $timezone = $event->hostTimezone();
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
            // Only a group appointment knows its seats; a single appointment keeps the shape it always had.
            if (isset($slot['seats_left'])) {
                $slots[$local->toDateString()]['seats'][$slot['start']->toIso8601ZuluString()] = $slot['seats_left'];
            }
        }

        $unavailable = $slots === [] && FeedHealth::blockingFor($selection);

        return compact('event', 'selection', 'days', 'locale', 'language', 'timezone', 'today', 'first', 'last', 'limit', 'slots', 'unavailable') + [
            'css' => PickerAssetController::url('picker.css'),
            'js' => PickerAssetController::url('picker.js'),
        ];
    }

    /**
     * The data of the month calendar (tag `booking:calendar` and the embed page share it).
     *
     * @param  list<mixed>  $months  Candidates for the month in order of preference (`YYYY-MM`); the current month is the fallback.
     * @return array<string, mixed>
     */
    public function calendar(EventType $event, string $locale, array $months, bool $sundayFirst, mixed $duration, mixed $requestedDay): array
    {
        $locale = str_replace('_', '-', $locale);
        $language = strtolower(explode('-', $locale)[0]);
        $selection = $this->selection($event, $duration);
        $timezone = $event->hostTimezone();
        $today = CarbonImmutable::today($timezone);
        $limit = $today->addDays($event->max_days_ahead);
        $currentMonth = $today->format('Y-m');
        $lastMonth = $limit->format('Y-m');
        // The fixed-width month strings compare in chronological order.
        $months[] = $currentMonth;
        foreach ($months as $month) {
            if (is_string($month) && preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)
                && $month >= $currentMonth && $month <= $lastMonth) {
                break;
            }
        }
        $first = CarbonImmutable::parse($month.'-01', $timezone)->locale($locale);
        $last = $first->endOfMonth()->startOfDay();
        $weekStart = $sundayFirst ? 0 : 1;
        $gridStart = $first->startOfWeek($weekStart);
        $gridEnd = $last->endOfWeek(($weekStart + 6) % 7)->startOfDay();
        $slots = [];
        $seats = [];
        foreach ($this->finder->slots($selection, $first, $last) as $slot) {
            $local = $slot['start']->setTimezone($timezone)->locale($locale);
            $slots[$local->toDateString()][$slot['start']->toIso8601ZuluString()] = $local->isoFormat('LT');
            if (isset($slot['seats_left'])) {
                $seats[$slot['start']->toIso8601ZuluString()] = $slot['seats_left'];
            }
        }

        $selected = is_string($requestedDay) && isset($slots[$requestedDay]) ? $requestedDay : null;
        if ($selected === null && $month === $currentMonth) {
            $selected = array_key_first($slots);
        }

        return compact(
            'event', 'selection', 'locale', 'language', 'timezone', 'today', 'currentMonth', 'lastMonth',
            'month', 'first', 'gridStart', 'gridEnd', 'weekStart', 'slots', 'seats', 'selected',
        ) + [
            'css' => PickerAssetController::url('calendar.css'),
            'js' => PickerAssetController::url('calendar.js'),
            'unavailable' => $slots === [] && FeedHealth::blockingFor($selection),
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

<?php

namespace Goldnead\StatamicBooking\Availability;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Database\Eloquent\Builder;

class SlotFinder
{
    /** @param iterable<BusySource> $busySources */
    public function __construct(private readonly iterable $busySources = []) {}

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable}> */
    public function slots(EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now = null, ?Booking $ignore = null): array
    {
        $duration = $type->duration_minutes;
        $interval = $type->slot_interval_minutes ?? $duration;

        if (! $type->active || $duration <= 0 || $interval <= 0 || $type->daily_limit === 0) {
            return [];
        }

        $schedule = Schedule::current();
        $zone = $schedule->timezone;
        $firstDay = $fromDate->setTimezone($zone)->startOfDay();
        $lastDay = $toDate->setTimezone($zone)->startOfDay();
        $now = ($now ?? CarbonImmutable::now())->setTimezone($zone);
        $earliest = $now->utc()->addMinutes($type->min_notice_minutes);
        $latest = $now->addDays($type->max_days_ahead)->utc();

        if ($firstDay > $lastDay || $firstDay > $latest || $lastDay->addDay() <= $earliest || $earliest > $latest) {
            return [];
        }

        $firstDay = $firstDay->max($earliest->setTimezone($zone)->startOfDay());
        $lastDay = $lastDay->min($latest->setTimezone($zone)->startOfDay());

        $overrides = Override::query()
            ->whereBetween('date', [$firstDay->toDateString(), $lastDay->toDateString()])
            ->get()
            ->keyBy(fn (Override $override) => $override->date->toDateString());

        $from = $firstDay->utc()->subMinutes($type->buffer_before_minutes);
        $to = $lastDay->addDay()->utc()->addMinutes($type->buffer_after_minutes);
        [$busy, $dailyCounts] = $this->bookingAvailability($type, $from, $to, $now, $ignore);
        $busy = array_merge($busy, $this->otherBusyTimes($from, $to));

        $slots = [];

        for ($day = $firstDay; $day <= $lastDay; $day = $day->addDay()->startOfDay()) {
            $date = $day->toDateString();
            if ($type->daily_limit !== null && ($dailyCounts[$date] ?? 0) >= $type->daily_limit) {
                continue;
            }

            $ranges = $overrides->get($date)->ranges ?? $schedule->weekly[strtolower($day->format('D'))] ?? [];
            foreach ($ranges as [$opens, $closes]) {
                $windowStart = CarbonImmutable::parse($date.' '.$opens, $zone)->utc();
                $windowEnd = CarbonImmutable::parse($date.' '.$closes, $zone)->utc();

                for ($start = $windowStart; $start <= $latest; $start = $start->addMinutes($interval)) {
                    $end = $start->addMinutes($duration);
                    if ($end > $windowEnd) {
                        break;
                    }

                    if ($start >= $earliest && ! $this->overlaps(
                        $start->subMinutes($type->buffer_before_minutes),
                        $end->addMinutes($type->buffer_after_minutes),
                        $busy,
                    )) {
                        $slots[$start->getTimestamp()] = ['start' => $start, 'end' => $end];
                    }
                }
            }
        }

        ksort($slots, SORT_NUMERIC);

        return array_values($slots);
    }

    public function isFree(EventType $type, CarbonImmutable $start, ?CarbonImmutable $now = null): bool
    {
        foreach ($this->slots($type, $start, $start, $now) as $slot) {
            if ($slot['start']->equalTo($start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{list<array{CarbonImmutable, CarbonImmutable}>, array<string, int>}
     */
    private function bookingAvailability(EventType $type, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, ?Booking $ignore): array
    {
        $bookings = Booking::query()
            ->where('scheduled_at', '<', $this->databaseTime($to))
            ->where(function (Builder $query) use ($now): void {
                $query->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])
                    ->orWhere(function (Builder $query) use ($now): void {
                        $query->where('status', Booking::STATUS_HELD)
                            ->where('hold_expires_at', '>', $this->databaseTime($now));
                    });
            });

        if ($ignore !== null) {
            $bookings->whereKeyNot($ignore->getKey());
        }

        $busy = [];
        $dailyCounts = [];

        foreach ($bookings->cursor() as $booking) {
            $start = $booking->scheduled_at?->toImmutable()->utc();
            if ($start === null) {
                continue;
            }

            if ($type->daily_limit !== null && $booking->event_type_id === $type->id && $start >= $from) {
                $date = $start->setTimezone($now->getTimezone())->toDateString();
                $dailyCounts[$date] = ($dailyCounts[$date] ?? 0) + 1;
            }

            if ($booking->duration_minutes > 0) {
                $end = $start->addMinutes($booking->duration_minutes);
                if ($end > $from) {
                    $busy[] = [$start, $end];
                }
            }
        }

        return [$busy, $dailyCounts];
    }

    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    private function otherBusyTimes(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $busy = [];

        foreach (Block::query()->where('starts_at', '<', $this->databaseTime($to))
            ->where('ends_at', '>', $this->databaseTime($from))->cursor() as $block) {
            $busy[] = [$block->starts_at->utc(), $block->ends_at->utc()];
        }

        foreach ($this->busySources as $source) {
            foreach ($source->busy($from, $to) as $span) {
                $busy[] = $span;
            }
        }

        return $busy;
    }

    /** @param list<array{CarbonImmutable, CarbonImmutable}> $busy */
    private function overlaps(CarbonImmutable $start, CarbonImmutable $end, array $busy): bool
    {
        foreach ($busy as [$busyStart, $busyEnd]) {
            if ($busyStart < $busyEnd && $start < $busyEnd && $busyStart < $end) {
                return true;
            }
        }

        return false;
    }

    private function databaseTime(CarbonImmutable $time): CarbonImmutable
    {
        return $time->setTimezone(date_default_timezone_get());
    }
}

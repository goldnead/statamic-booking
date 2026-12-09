<?php

namespace Goldnead\StatamicBooking\Availability;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Contracts\HostBusySource;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Database\Eloquent\Builder;

class SlotFinder
{
    /**
     * The longest appointment the lookup for existing bookings allows for. The event type form
     * enforces it (EventTypesController, duration_minutes max:1440), so raise both together.
     */
    private const MAX_DURATION_MINUTES = 1440;

    /** @param iterable<BusySource> $busySources */
    public function __construct(private readonly iterable $busySources = []) {}

    /**
     * Both bounds are inclusive calendar days in the schedule timezone.
     * Each input supplies its date via toDateString().
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    public function slots(EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now = null, ?Booking $ignore = null): array
    {
        return $this->slotsForHost($type->resolveHost(), $type, $fromDate, $toDate, $now, $ignore);
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable}> */
    private function slotsForHost(Host $host, EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now, ?Booking $ignore): array
    {
        $duration = $type->duration_minutes;
        $interval = $type->slot_interval_minutes ?? $duration;

        if (! $host->active || ! $type->active || $duration <= 0 || $interval <= 0 || $type->daily_limit === 0) {
            return [];
        }

        $schedule = Schedule::forHost($host);
        $defaultHostId = Host::default()->id;
        $zone = $schedule->timezone;
        $firstDay = CarbonImmutable::parse($fromDate->toDateString(), $zone);
        $lastDay = CarbonImmutable::parse($toDate->toDateString(), $zone);
        $now = ($now ?? CarbonImmutable::now())->setTimezone($zone);
        $earliest = $now->utc()->addMinutes($type->min_notice_minutes);
        $latest = $now->addDays($type->max_days_ahead)->utc();

        if ($firstDay > $lastDay || $firstDay > $latest || $lastDay->addDay() <= $earliest || $earliest > $latest) {
            return [];
        }

        $firstDay = $firstDay->max($earliest->setTimezone($zone)->startOfDay());
        $lastDay = $lastDay->min($latest->setTimezone($zone)->startOfDay());

        $overrides = Override::query()
            ->forHost($host, $defaultHostId)
            ->whereBetween('date', [$firstDay->toDateString(), $lastDay->toDateString()])
            ->get()
            ->keyBy(fn (Override $override) => $override->date->toDateString());

        $from = $firstDay->utc()->subMinutes($type->buffer_before_minutes);
        $to = $lastDay->addDay()->utc()->addMinutes($type->buffer_after_minutes);
        [$busy, $dailyCounts] = $this->bookingAvailability($host, $type, $from, $to, $now, $ignore);
        $busy = array_merge($busy, $this->otherBusyTimes($host, $from, $to));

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
        $host = $type->resolveHost();
        $day = $start->setTimezone(Schedule::forHost($host)->timezone);

        foreach ($this->slotsForHost($host, $type, $day, $day, $now, null) as $slot) {
            if ($slot['start']->equalTo($start)) {
                return true;
            }
        }

        return false;
    }

    public function overlapsBooking(Booking $booking, EventType $type, CarbonImmutable $now): bool
    {
        if ($booking->scheduled_at === null) {
            return false;
        }

        $type = $booking->snapshot($type) ?? $type;
        $from = $booking->scheduled_at->subMinutes($type->buffer_before_minutes);
        $to = $booking->scheduled_at->addMinutes(($booking->duration_minutes ?? $type->duration_minutes) + $type->buffer_after_minutes);
        $host = ($booking->host_id === null ? null : Host::query()->find($booking->host_id)) ?? Host::default();
        [$busy] = $this->bookingAvailability($host, $type, $from, $to, $now, $booking);

        return $this->overlaps($from, $to, array_merge($busy, $this->otherBusyTimes($host, $from, $to)));
    }

    /**
     * @return array{list<array{CarbonImmutable, CarbonImmutable}>, array<string, int>}
     */
    private function bookingAvailability(Host $host, EventType $type, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, ?Booking $ignore): array
    {
        // An existing booking blocks its own buffers too, so the buffers of every type decide how
        // far from the window a booking can still reach into it.
        $buffers = EventType::query()->get(['id', 'buffer_before_minutes', 'buffer_after_minutes'])->keyBy('id');
        $maxBefore = (int) $buffers->max('buffer_before_minutes');
        $maxAfter = (int) $buffers->max('buffer_after_minutes');

        $bookings = Booking::query()
            ->forHost($host)
            // Look back for the longest appointment (see self::MAX_DURATION_MINUTES) plus the longest
            // after-buffer, and ahead for the longest before-buffer.
            ->where('scheduled_at', '>=', UtcDateTime::format($from->subMinutes(self::MAX_DURATION_MINUTES + $maxAfter)))
            ->where('scheduled_at', '<', UtcDateTime::format($to->addMinutes($maxBefore)))
            ->where(function (Builder $query) use ($now): void {
                $query->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED])
                    ->orWhere(function (Builder $query) use ($now): void {
                        $query->where('status', Booking::STATUS_HELD)
                            ->where('hold_expires_at', '>', UtcDateTime::format($now));
                    });
            });

        if ($ignore !== null) {
            $bookings->whereKeyNot($ignore->getKey());
        }

        $busy = [];
        $dailyCounts = [];

        foreach ($bookings->cursor() as $booking) {
            $start = $booking->scheduled_at;
            if ($start === null) {
                continue;
            }

            if ($type->daily_limit !== null && $booking->event_type_id === $type->id && $start >= $from) {
                $date = $start->setTimezone($now->getTimezone())->toDateString();
                $dailyCounts[$date] = ($dailyCounts[$date] ?? 0) + 1;
            }

            $duration = $booking->duration_minutes ?? $type->duration_minutes;
            if ($duration > 0) {
                // Bookings without a type of their own (Cal.com) carry no buffers.
                $own = $booking->type_snapshot !== null
                    ? $booking->snapshot($type)
                    : ($booking->event_type_id === null ? null : $buffers->get($booking->event_type_id));
                $blockStart = $start->subMinutes($own->buffer_before_minutes ?? 0);
                $blockEnd = $start->addMinutes($duration + ($own->buffer_after_minutes ?? 0));
                if ($blockEnd > $from && $blockStart < $to) {
                    $busy[] = [$blockStart, $blockEnd];
                }
            }
        }

        return [$busy, $dailyCounts];
    }

    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    private function otherBusyTimes(Host $host, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $busy = [];

        foreach (Block::query()->forHost($host)->where('starts_at', '<', UtcDateTime::format($to))
            ->where('ends_at', '>', UtcDateTime::format($from))->cursor() as $block) {
            $busy[] = [$block->starts_at, $block->ends_at];
        }

        foreach ($this->busySources as $source) {
            // A source that knows whose calendar it reads gives only this host's times; one that does not counts for everybody.
            $spans = $source instanceof HostBusySource ? $source->busyForHost($host, $from, $to) : $source->busy($from, $to);
            foreach ($spans as $span) {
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
}

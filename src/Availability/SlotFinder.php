<?php

namespace Goldnead\StatamicBooking\Availability;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Contracts\HostBusySource;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GroupSession;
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
     * Each input supplies its date via toDateString(). A group type adds `seats_left` and `capacity` to each slot.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, seats_left?: int, capacity?: int}>
     */
    public function slots(EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now = null, ?Booking $ignore = null): array
    {
        return $type->isCollective()
            ? $this->collectiveSlots($type, $fromDate, $toDate, $now, $ignore)
            : $this->slotsForHost($type->resolveHost(), $type, $fromDate, $toDate, $now, $ignore);
    }

    /**
     * A collective type: only starts at which every required host is free, each with their own hours, zone, calendars
     * and buffers. Every host is computed alone on a fine grid (every start the host could take, in UTC), the sets are
     * cut down to the common starts, and those are thinned to the type's own interval counted on the organiser's
     * clock (a one-hour interval means on the hour, whatever the other hosts' zones are). The intersection is
     * made in UTC only, so a daylight-saving change in one zone cannot shift it.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function collectiveSlots(EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now, ?Booking $ignore): array
    {
        $interval = $type->slot_interval_minutes ?? $type->duration_minutes;
        $required = $type->hosts()->get()->filter(fn (Host $host) => $host->isRequired());

        // A required host that is switched off, or no required host at all: nothing to offer.
        if ($interval <= 0 || $required->isEmpty() || $required->contains(fn (Host $host) => ! $host->active)) {
            return [];
        }

        $fine = clone $type;
        $fine->kind = EventType::KIND_SINGLE;
        $fine->slot_interval_minutes = $this->gcd($interval, 15);

        // The days are the organiser's. Another host's calendar day covers other UTC hours, so each host is asked for a
        // day more on both sides and the result is cut back to the organiser's window.
        $organiserZone = Schedule::forHost($type->resolveHost())->timezone;
        $windowStart = CarbonImmutable::parse($fromDate->toDateString(), $organiserZone)->utc()->getTimestamp();
        $windowEnd = CarbonImmutable::parse($toDate->toDateString(), $organiserZone)->addDay()->utc()->getTimestamp();

        $common = null;
        foreach ($required as $host) {
            $starts = [];
            foreach ($this->slotsForHost($host, $fine, $fromDate->subDay(), $toDate->addDay(), $now, $ignore, align: true) as $slot) {
                $timestamp = $slot['start']->getTimestamp();
                if ($timestamp >= $windowStart && $timestamp < $windowEnd) {
                    $starts[$timestamp] = $slot;
                }
            }
            $common = $common === null ? $starts : array_intersect_key($common, $starts);

            if ($common === []) {
                return [];
            }
        }

        $slots = [];
        foreach ($common as $timestamp => $slot) {
            $local = $slot['start']->setTimezone($organiserZone);
            if ((($local->hour * 60) + $local->minute) % $interval === 0) {
                $slots[] = $slot;
            }
        }

        return $slots;
    }

    /** The optional hosts of a collective type that are free at this start (the required ones are known to be). @return list<Host> */
    public function freeOptionalHosts(EventType $type, CarbonImmutable $start, ?CarbonImmutable $now = null, ?Booking $ignore = null): array
    {
        $fine = clone $type;
        $fine->kind = EventType::KIND_SINGLE;
        $fine->slot_interval_minutes = $this->gcd($type->slot_interval_minutes ?? $type->duration_minutes, 15);
        $free = [];

        foreach ($type->hosts()->get() as $host) {
            if ($host->isRequired() || ! $host->active) {
                continue;
            }

            $day = $start->setTimezone(Schedule::forHost($host)->timezone);
            foreach ($this->slotsForHost($host, $fine, $day, $day, $now, $ignore, align: true) as $slot) {
                if ($slot['start']->equalTo($start)) {
                    $free[] = $host;

                    break;
                }
            }
        }

        return $free;
    }

    private function gcd(int $a, int $b): int
    {
        return $b === 0 ? max(1, $a) : $this->gcd($b, $a % $b);
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable, seats_left?: int, capacity?: int}> */
    private function slotsForHost(Host $host, EventType $type, CarbonImmutable $fromDate, CarbonImmutable $toDate, ?CarbonImmutable $now, ?Booking $ignore, bool $align = false): array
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
        [$busy, $dailyCounts, $groups] = $this->bookingAvailability($host, $type, $from, $to, $now, $ignore);
        $busy = array_merge($busy, $this->otherBusyTimes($host, $from, $to));

        // A group type: the capacity a session was opened with, by start (a session with guests keeps it, whatever the type says now).
        $sessions = $type->isGroup()
            ? GroupSession::query()->where('event_type_id', $type->id)->where('host_id', $host->id)
                ->where('starts_at', '>=', UtcDateTime::format($from))->where('starts_at', '<', UtcDateTime::format($to))
                ->get()->keyBy(fn (GroupSession $session) => $session->starts_at->getTimestamp())
            : collect();

        $slots = [];

        for ($day = $firstDay; $day <= $lastDay; $day = $day->addDay()->startOfDay()) {
            $date = $day->toDateString();
            $dayFull = $type->daily_limit !== null && ($dailyCounts[$date] ?? 0) >= $type->daily_limit;
            // A full day closes a group type only for new sessions: a session that is open keeps taking guests.
            if ($dayFull && ! $type->isGroup()) {
                continue;
            }

            $ranges = $overrides->get($date)->ranges ?? $schedule->weekly[strtolower($day->format('D'))] ?? [];
            foreach ($ranges as [$opens, $closes]) {
                $windowStart = CarbonImmutable::parse($date.' '.$opens, $zone)->utc();
                $windowEnd = CarbonImmutable::parse($date.' '.$closes, $zone)->utc();

                $start = $windowStart;
                if ($align && ($rest = $start->getTimestamp() % ($interval * 60)) !== 0) {
                    // Collective: starts lie on the wall clock grid (interval divides 15), not on this host's window start.
                    $start = $start->addSeconds(($interval * 60) - $rest);
                }

                for (; $start <= $latest; $start = $start->addMinutes($interval)) {
                    $end = $start->addMinutes($duration);
                    if ($end > $windowEnd) {
                        break;
                    }

                    if ($start < $earliest) {
                        continue;
                    }

                    $slotStart = $start->subMinutes($type->buffer_before_minutes);
                    $slotEnd = $end->addMinutes($type->buffer_after_minutes);
                    $timestamp = $start->getTimestamp();

                    if ($type->isGroup()) {
                        $group = $groups[$timestamp] ?? null;
                        if ($dayFull && $group === null) {
                            continue;
                        }

                        $row = $sessions->get($timestamp);
                        $capacity = $group !== null ? ($row->capacity ?? (int) $type->capacity) : (int) $type->capacity;
                        $left = $capacity - ($group['seats'] ?? 0);
                        // A cancelled session that still has a paying guest (a late payment) takes nobody else.
                        if ($group !== null && $row !== null && $row->status !== GroupSession::STATUS_OPEN) {
                            continue;
                        }
                        // The guests of this very session do not block it; every other session of the host does.
                        $others = array_merge($busy, array_column(array_diff_key($groups, [$timestamp => true]), 'interval'));
                        if ($left > 0 && ! $this->overlaps($slotStart, $slotEnd, $others)) {
                            $slots[$timestamp] = ['start' => $start, 'end' => $end, 'seats_left' => $left, 'capacity' => $capacity];
                        }

                        continue;
                    }

                    if (! $this->overlaps($slotStart, $slotEnd, $busy)) {
                        $slots[$timestamp] = ['start' => $start, 'end' => $end];
                    }
                }
            }
        }

        ksort($slots, SORT_NUMERIC);

        return array_values($slots);
    }

    public function isFree(EventType $type, CarbonImmutable $start, ?CarbonImmutable $now = null, ?Booking $ignore = null): bool
    {
        $day = $start->setTimezone($type->hostTimezone());

        foreach ($this->slots($type, $day, $day, $now, $ignore) as $slot) {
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
        $hosts = $booking->hosts()->get();
        if ($hosts->isEmpty()) {
            $hosts = collect([($booking->host_id === null ? null : Host::query()->find($booking->host_id)) ?? Host::default()]);
        }

        // A collective booking is in the way when it collides for any of the hosts who sit in it.
        foreach ($hosts as $host) {
            [$busy, , $groups] = $this->bookingAvailability($host, $type, $from, $to, $now, $booking);
            // The other guests of the booking's own session share its time; any other session of the host is in the way.
            $busy = array_merge($busy, array_column(array_diff_key($groups, [$booking->scheduled_at->getTimestamp() => true]), 'interval'));

            if ($this->overlaps($from, $to, array_merge($busy, $this->otherBusyTimes($host, $from, $to)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Busy spans, bookings per day (a group session counts once), and the group sessions by start timestamp
     * (seats taken and the span they block).
     *
     * @return array{list<array{CarbonImmutable, CarbonImmutable}>, array<string, int>, array<int, array{seats: int, interval: array{CarbonImmutable, CarbonImmutable}}>}
     */
    private function bookingAvailability(Host $host, EventType $type, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $now, ?Booking $ignore): array
    {
        // An existing booking blocks its own buffers too, so the buffers of every type decide how
        // far from the window a booking can still reach into it.
        $buffers = EventType::query()->get(['id', 'buffer_before_minutes', 'buffer_after_minutes'])->keyBy('id');
        $maxBefore = (int) $buffers->max('buffer_before_minutes');
        $maxAfter = (int) $buffers->max('buffer_after_minutes');

        $bookings = Booking::query()
            // The host's own bookings, and the collective ones the host sits in without being the organiser.
            ->where(fn (Builder $query) => $query->forHost($host)->orWhereIn('id', function ($sub) use ($host): void {
                $sub->select('booking_id')->from(Booking::tableName().'_booking_hosts')->where('host_id', $host->id);
            }))
            // Look back for the longest appointment (see self::MAX_DURATION_MINUTES) plus the longest
            // after-buffer, and ahead for the longest before-buffer.
            ->where('scheduled_at', '>=', UtcDateTime::format($from->subMinutes(self::MAX_DURATION_MINUTES + $maxAfter)))
            ->where('scheduled_at', '<', UtcDateTime::format($to->addMinutes($maxBefore)))
            ->occupying($now);

        if ($ignore !== null) {
            $bookings->whereKeyNot($ignore->getKey());
        }

        $busy = [];
        $dailyCounts = [];
        $groups = [];

        foreach ($bookings->cursor() as $booking) {
            $start = $booking->scheduled_at;
            if ($start === null) {
                continue;
            }

            $timestamp = $start->getTimestamp();
            // The guests of one group session share its time: they are seats, not separate busy spans.
            $inSession = $type->isGroup() && $booking->session_id !== null && $booking->event_type_id === $type->id;

            // The limit counts appointments: a session is one, however many guests it has.
            if ($type->daily_limit !== null && $booking->event_type_id === $type->id && $start >= $from && ! ($inSession && isset($groups[$timestamp]))) {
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
                    if ($inSession) {
                        // Guests with different durations (a type with several) share one session: it blocks the longest of them.
                        $known = $groups[$timestamp]['interval'] ?? null;
                        $groups[$timestamp]['seats'] = ($groups[$timestamp]['seats'] ?? 0) + 1;
                        $groups[$timestamp]['interval'] = [$known === null ? $blockStart : min($known[0], $blockStart), $known === null ? $blockEnd : max($known[1], $blockEnd)];
                    } else {
                        $busy[] = [$blockStart, $blockEnd];
                    }
                }
            }
        }

        $proposals = Booking::query()->where('status', Booking::STATUS_REQUESTED)
            ->where('meta->proposals_expire_at', '>', UtcDateTime::format($now))
            ->whereJsonContains('meta->proposal_host_ids', $host->id);
        if ($ignore !== null) {
            $proposals->whereKeyNot($ignore->getKey());
        }

        foreach ($proposals->cursor() as $booking) {
            $own = $booking->snapshot() ?? $type;
            foreach ($booking->meta['proposals'] as $value) {
                $start = CarbonImmutable::parse($value);
                $blockStart = $start->subMinutes($own->buffer_before_minutes ?? 0);
                $blockEnd = $start->addMinutes(($booking->duration_minutes ?? $own->duration_minutes) + ($own->buffer_after_minutes ?? 0));
                if ($blockEnd > $from && $blockStart < $to) {
                    $busy[] = [$blockStart, $blockEnd];
                }
            }
        }

        return [$busy, $dailyCounts, $groups];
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

<?php

namespace Goldnead\StatamicBooking\Integrations\Insights;

use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How much time the period's appointments take up.
 *
 * On `scheduled_at`, like {@see Scheduled}, and for the same reason: this is
 * the calendar's question. An hour booked in June for September fills a
 * September afternoon, not a June one.
 *
 * **A group session's time is counted once, not once per guest.** Eight guests
 * in a one-hour session are one hour of the host's diary. A single or collective
 * booking is one row and counts its own duration; a session contributes the
 * largest duration among its remaining guest rows, which is the session's length
 * (every guest row carries the same one).
 *
 * **Cancelled appointments do not count.** An hour that was called off is an
 * hour nobody spent, and a diary figure that included it would answer a
 * question nobody asks — this is the number a person looks at to see how full a
 * month was. It is the one place in this directory where the window is narrowed
 * for everything at once, which is why the condition sits in `inPeriod()`
 * rather than in the figure: the series and any future split inherit it and
 * cannot forget it.
 *
 * The unit is whole seconds, as the contract requires; the screen turns them
 * into something readable. `duration_minutes` is nullable — a provider that
 * reports no length contributes nothing rather than a guess.
 */
class HoursBooked extends BookingMetric
{
    protected function timestamp(): string
    {
        return 'scheduled_at';
    }

    public function handle(): string
    {
        return 'booking.hours_booked';
    }

    public function label(): string
    {
        return __('statamic-booking::messages.metric_hours_booked');
    }

    public function description(): ?string
    {
        return __('statamic-booking::messages.metric_hours_booked_description');
    }

    public function unit(): string
    {
        return Unit::DURATION;
    }

    /** The appointments that are actually happening. */
    protected function inPeriod(MetricQuery $query, ?string $column = null): Builder
    {
        return parent::inPeriod($query, $column)->whereNull('cancelled_at');
    }

    public function value(MetricQuery $query): int|float|null
    {
        if (! $this->available()) {
            return null;
        }

        $rows = $this->inPeriod($query);

        $sessions = (clone $rows)->whereNotNull('session_id')
            ->selectRaw('session_id, max(duration_minutes) as minutes')
            ->groupBy('session_id');

        $minutes = (int) (clone $rows)->whereNull('session_id')->sum('duration_minutes')
            + (int) DB::query()->fromSub($sessions, 'sessions')->sum('minutes');

        return $minutes * 60;
    }

    public function series(MetricQuery $query): array
    {
        if (! $this->available()) {
            return [];
        }

        $rows = $this->inPeriod($query);

        $single = $this->bucketed((clone $rows)->whereNull('session_id'), $query, 'sum(duration_minutes)');

        // One row per session and bucket, then summed per bucket: the same
        // "once per session" rule as the figure, drawn over time.
        $sessions = (clone $rows)->whereNotNull('session_id')
            ->selectRaw($this->bucketExpression($query).' as bucket, session_id, max(duration_minutes) as minutes')
            ->groupBy('bucket', 'session_id');

        $perSession = DB::query()->fromSub($sessions, 'sessions')
            ->selectRaw('bucket, sum(minutes) as measured')
            ->groupBy('bucket')
            ->pluck('measured', 'bucket')
            ->all();

        $series = [];

        foreach (array_unique([...array_keys($single), ...array_keys($perSession)]) as $bucket) {
            $series[$bucket] = ((int) ($single[$bucket] ?? 0) + (int) ($perSession[$bucket] ?? 0)) * 60;
        }

        ksort($series);

        return $series;
    }
}

<?php

namespace Goldnead\StatamicBooking\Integrations\Insights;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicInsights\Contracts\HasBreakdowns;
use Goldnead\StatamicInsights\Support\MetricQuery;
use Goldnead\StatamicInsights\Support\Unit;
use Illuminate\Database\Query\Builder;

/**
 * How many guests the period's appointments have: one per booking row.
 *
 * The companion of {@see Scheduled}. Where that counts an appointment once,
 * however many people sit in it, this counts the people: a group session with
 * three guests is one appointment and three guests here. Single and collective
 * bookings are one row each, so for them the two figures are the same.
 *
 * **On `scheduled_at`**, like {@see Scheduled}: the guests of that fortnight.
 *
 * **Cancelled and rejected rows do not count.** A guest who called off is not a
 * guest of the session any more, which is the opposite of {@see Scheduled}
 * (that one keeps cancelled appointments, because they were appointments in the
 * window). Held and expired payment holds are left out for the same reason as
 * there: they never became bookings.
 */
class Guests extends BookingMetric implements HasBreakdowns
{
    protected function timestamp(): string
    {
        return 'scheduled_at';
    }

    public function handle(): string
    {
        return 'booking.guests';
    }

    public function label(): string
    {
        return __('statamic-booking::messages.metric_guests');
    }

    public function description(): ?string
    {
        return __('statamic-booking::messages.metric_guests_description');
    }

    public function unit(): string
    {
        return Unit::COUNT;
    }

    /** The guests who are still coming. */
    protected function inPeriod(MetricQuery $query, ?string $column = null): Builder
    {
        return parent::inPeriod($query, $column)->whereNotIn('status', [Booking::STATUS_CANCELLED, Booking::STATUS_REJECTED]);
    }

    public function value(MetricQuery $query): int|float|null
    {
        if (! $this->available()) {
            return null;
        }

        return (int) $this->inPeriod($query)->count();
    }

    public function series(MetricQuery $query): array
    {
        if (! $this->available()) {
            return [];
        }

        return array_map(
            fn ($measured) => (int) $measured,
            $this->bucketed($this->inPeriod($query), $query, 'count(*)'),
        );
    }

    public function breakdowns(): array
    {
        return [
            'endpoint' => __('statamic-booking::messages.metric_breakdown_endpoint'),
        ];
    }

    public function breakdown(MetricQuery $query, string $dimension, int $limit = 20): array
    {
        if (! $this->available() || ! array_key_exists($dimension, $this->breakdowns())) {
            return [];
        }

        return $this->labelled(
            $this->splitByColumn($this->inPeriod($query), $query, $dimension, 'count(*)', $limit),
            $dimension,
        );
    }
}

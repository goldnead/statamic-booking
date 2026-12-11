<?php

namespace Goldnead\StatamicBooking\Actions;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\BookingService;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProposeBooking extends BookingStatusAction
{
    protected static $handle = 'statamic_booking_propose_booking';

    protected $icon = 'calendar';

    protected const LABEL = 'propose_booking';

    protected const STATUSES = [Booking::STATUS_REQUESTED];

    public function visibleTo($item): bool
    {
        return parent::visibleTo($item) && app(BookingService::class)->proposalType($item) !== null;
    }

    protected function fieldItems(): array
    {
        $booking = $this->items->first();
        if (! $booking instanceof Booking) {
            return [];
        }

        $timezone = $booking->eventType?->hostTimezone() ?? 'UTC';
        $fields = [];
        foreach (['first', 'second', 'third'] as $index => $choice) {
            $fields[$choice] = [
                'type' => 'proposal_slot',
                'display' => __('statamic-booking::cp.proposal_'.$choice),
                'url' => cp_route('booking.bookings.proposal-slots', ['booking' => $booking->id]),
                'timezone' => $timezone,
                'today' => CarbonImmutable::now($timezone)->toDateString(),
                'validate' => [$index === 0 ? 'required' : 'nullable', 'date_format:Y-m-d\\TH:i:s\\Z'],
            ];
        }

        return $fields + [
            'note' => [
                'type' => 'textarea',
                'display' => __('statamic-booking::cp.proposal_note'),
                'character_limit' => 500,
                'validate' => ['nullable', 'string', 'max:500'],
            ],
        ];
    }

    public function run($items, $values): void
    {
        $starts = array_filter(array_intersect_key($values, array_flip(['first', 'second', 'third'])));
        try {
            app(BookingService::class)->propose(
                $items->first(),
                array_map(fn (string $start) => CarbonImmutable::parse($start), array_values($starts)),
                $values['note'] ?? null,
            );
        } catch (ValidationException $e) {
            // Statamic renders exceptions from run() as an unsuccessful action toast.
            throw new RuntimeException($e->getMessage(), previous: $e);
        }
    }
}

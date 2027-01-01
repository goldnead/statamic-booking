<?php

namespace Goldnead\StatamicBooking\Events;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The seam. What happens next belongs to the site, not to this addon.
 *
 * Dispatched once per real change, never on a redelivery — the recorder only
 * fires when the row actually moved. A listener may therefore assume it is
 * being told something new.
 *
 * Covers both "the visitor cancelled" and "the organiser declined a request";
 * `$booking->status` says which.
 */
class BookingCancelled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @var array<string, mixed> */
    public readonly array $payload;

    /**
     * @param  array<string, mixed>  $payload  The provider's booking object as delivered. See {@see BookingMade}.
     */
    public function __construct(
        public readonly Booking $booking,
        array $payload = [],
        public readonly bool $byGuest = false,
        /** The request ran out by itself: neither the guest nor the host cancelled it. */
        public readonly bool $expired = false,
    ) {
        $this->payload = $booking->isNative() ? TypeSnapshot::payload($booking) + $payload : $payload;
    }
}

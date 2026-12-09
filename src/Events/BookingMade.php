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
 * Also dispatched when a request that needed confirming is accepted: that is
 * the moment the appointment starts to exist.
 */
class BookingMade implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @var array<string, mixed> */
    public readonly array $payload;

    /**
     * @param  array<string, mixed>  $payload  Native events include the event type snapshot and labelled answers.
     *                                         For Cal.com, this is the provider's booking object as delivered
     *                                         (Cal.com: the `payload` key). The row keeps only what
     *                                         every site needs; whatever a site hangs its own
     *                                         consequences on — `metadata` from the booking link,
     *                                         form `responses` — is here. It carries personal data
     *                                         and is not stored.
     */
    public function __construct(
        public readonly Booking $booking,
        array $payload = [],
    ) {
        $this->payload = $booking->isNative() ? TypeSnapshot::payload($booking) + $payload : $payload;
    }
}

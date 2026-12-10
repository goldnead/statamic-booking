<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Conference\Conference;

class BookingCancelledMail extends BookingMail
{
    public bool $guestRefundDue = false;

    public readonly ?string $coachingCreditEffect;

    public function __construct(
        Booking $booking,
        EventType $type,
        ?string $host,
        public readonly bool $refundDue = false,
        bool $guestRefundDue = false,
        public readonly bool $forHost = false,
    ) {
        parent::__construct($booking, $type);
        $this->guestRefundDue = $guestRefundDue;
        $this->coachingCreditEffect = match ($booking->meta['coaching']['credit_effect'] ?? null) {
            'released' => 'coaching_credit_released',
            'consumed' => 'coaching_credit_consumed',
            default => null,
        };
        $this->calendar($booking, $type, $host, true, Conference::sequence($booking, cancellation: true));
    }

    public function build(): self
    {
        $this->calendarMime('CANCEL');

        $notice = match (true) {
            $this->refundDue => __('statamic-booking::native.refund_due'),
            $this->guestRefundDue => __('statamic-booking::native.refund_guest'),
            default => null,
        };

        if ($this->coachingCreditEffect !== null) {
            $coachingNotice = __('statamic-booking::native.'.$this->coachingCreditEffect);
            $notice = $notice === null ? $coachingNotice : $notice.' '.$coachingNotice;
        }

        return $this->template(
            // A declined request has its own template; without one the plain texts of the addon go out.
            $this->forHost ? 'cancelled-host' : ($this->bookingStatus === Booking::STATUS_REJECTED ? 'rejected' : 'cancelled'),
            __('statamic-booking::native.'.$this->bookingStatus.'_mail', ['title' => $this->title]),
            'statamic-booking::mail.cancelled',
            notice: $notice,
        );
    }
}

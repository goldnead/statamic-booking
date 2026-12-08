<?php

namespace Goldnead\StatamicBooking\Native\Mail;

use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;

class HostNotificationMail extends BookingMail
{
    private bool $pastPayment = false;

    private int|string|null $duplicatePaymentId = null;

    private bool $doubleBooked = false;

    private bool $coachingFailed = false;

    public ?string $notice = null;

    public function __construct(Booking $booking, EventType $type, int|string|null $duplicatePaymentId = null)
    {
        parent::__construct($booking, $type);
        $this->duplicatePaymentId = $duplicatePaymentId;
        $this->coachingFailed = in_array($booking->meta['coaching']['outcome'] ?? null, ['rejected', 'error'], true);
        $this->pastPayment = ($booking->meta['conflict'] ?? null) === 'past';
        $this->doubleBooked = ($booking->meta['conflict'] ?? null) === true;
    }

    public function build(): self
    {
        $this->notice = match (true) {
            $this->duplicatePaymentId !== null => __('statamic-booking::native.duplicate_payment', ['payment_id' => $this->duplicatePaymentId]),
            $this->pastPayment => __('statamic-booking::native.payment_past'),
            $this->doubleBooked => __('statamic-booking::native.payment_conflict'),
            default => null,
        };

        if ($this->coachingFailed) {
            $coachingNotice = __('statamic-booking::native.coaching_failed');
            $this->notice = $this->notice === null ? $coachingNotice : $this->notice.' '.$coachingNotice;
        }

        return $this->template(
            'host',
            __('statamic-booking::native.host_subject', ['title' => $this->title]),
            'statamic-booking::mail.host',
            notice: $this->notice,
        );
    }
}

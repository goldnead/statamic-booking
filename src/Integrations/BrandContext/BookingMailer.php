<?php

namespace Goldnead\StatamicBooking\Integrations\BrandContext;

use Goldnead\BrandContext\Contracts\SenderIdentityResolver;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Mail\BookingMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BookingMailer
{
    public function __construct(private readonly SenderIdentityResolver $identities) {}

    /**
     * Whether the mail was handed to the queue. A refused sender identity is not
     * an exception, so the caller learns about it only from the return value.
     */
    public function queue(Booking $booking, string $recipient, BookingMail $mail): bool
    {
        $brandId = $booking->meta['brand_id'] ?? null;
        $identity = $this->identities->resolve(is_int($brandId) ? $brandId : null);

        if (! $identity->maySend()) {
            Log::error($identity->refusal ?? 'statamic-booking: brand sender refused.', [
                'brand_id' => $brandId,
                'booking_external_id' => $booking->external_id,
                'mail' => class_basename($mail),
            ]);

            return false;
        }

        if ($identity->fromAddress !== null) {
            $mail->from($identity->fromAddress, $identity->fromName);
        }

        $pending = $identity->mailer === null ? Mail::to($recipient) : Mail::mailer($identity->mailer)->to($recipient);
        $pending->locale($identity->locale ?? app()->getLocale())->queue($mail);

        return true;
    }
}

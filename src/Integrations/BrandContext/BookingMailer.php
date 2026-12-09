<?php

namespace Goldnead\StatamicBooking\Integrations\BrandContext;

use Goldnead\BrandContext\Contracts\SenderIdentityResolver;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Native\Mail\BookingMail;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Mail\Mailable;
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

        return $this->send(is_int($brandId) ? $brandId : null, $recipient, $mail, [
            'brand_id' => $brandId,
            'booking_external_id' => $booking->external_id,
        ], Language::normalize($booking->snapshotLanguage()) ?? Language::normalize($booking->eventType?->language));
    }

    /** A mail to the host that belongs to no booking, sent from the default brand's sender. Same return value as `queue`. */
    public function queueForHost(string $recipient, Mailable $mail): bool
    {
        return $this->send(null, $recipient, $mail, []);
    }

    /** @param array<string, mixed> $context */
    private function send(?int $brandId, string $recipient, Mailable $mail, array $context, ?string $language = null): bool
    {
        $identity = $this->identities->resolve($brandId);

        if (! $identity->maySend()) {
            Log::error($identity->refusal ?? 'statamic-booking: brand sender refused.', $context + [
                'mail' => class_basename($mail),
            ]);

            return false;
        }

        if ($identity->fromAddress !== null) {
            $mail->from($identity->fromAddress, $identity->fromName);
        }

        $pending = $identity->mailer === null ? Mail::to($recipient) : Mail::mailer($identity->mailer)->to($recipient);
        // The language of the booking comes first: a guest who booked in English gets every later mail in English,
        // whichever brand sends it and whoever (host in the control panel, a queue worker) triggers it.
        $pending->locale($language ?? $identity->locale ?? app()->getLocale())->queue($mail);

        return true;
    }
}

<?php

namespace Goldnead\StatamicBooking\Integrations\Leadhub;

use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

class LeadhubBridge
{
    private const FACADE = '\Goldnead\Leadhub\Facades\LeadHub';

    public static function register(): void
    {
        if (class_exists(self::FACADE)) {
            Event::listen([BookingMade::class, BookingRequested::class], self::record(...));
        }
    }

    private static function record(BookingMade|BookingRequested $event): void
    {
        $booking = $event->booking;
        if ($booking->event_type_id === null || ! $booking->email) {
            return;
        }

        $type = $event instanceof BookingMade ? 'booking.made' : 'booking.requested';
        $facade = self::FACADE;

        try {
            $facade::ingest([
                'email' => $booking->email,
                'type' => $type,
                'summary' => trim(($booking->eventType->title ?? $booking->endpoint).' '.$booking->scheduled_at?->utc()->toIso8601String()),
                'source_type' => 'booking',
                'source_id' => $booking->external_id,
                'dedupe_key' => 'booking:'.$booking->external_id.':'.$type,
                'contact' => ['full_name' => $booking->name],
            ]);
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not record the booking in Leadhub.', [
                'booking_external_id' => $booking->external_id,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}

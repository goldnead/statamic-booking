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

        $facade = self::FACADE;

        try {
            if ($facade::findByEmail($booking->email) === null) {
                $facade::create([
                    'email' => $booking->email,
                    'full_name' => $booking->name,
                    'source' => 'booking',
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not ensure a guest contact in Leadhub.', [
                'booking_external_id' => $booking->external_id,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}

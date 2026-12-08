<?php

use Goldnead\StatamicBooking\Models\Booking;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $bookings = Booking::query()->where('status', Booking::STATUS_CANCELLED)
            ->where('endpoint', 'like', 'native:%')
            ->whereIn('meta->reason', Booking::HOLD_RELEASE_REASONS);

        Booking::withoutTimestamps(function () use ($bookings): void {
            foreach ($bookings->lazyById() as $booking) {
                $meta = $booking->meta ?? [];
                unset($meta['checkout_manage_token']);
                $booking->fill([
                    'status' => Booking::STATUS_EXPIRED,
                    'cancelled_at' => null,
                    'meta' => $meta,
                ])->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        // The old timestamp and encrypted token cannot be recovered.
    }
};

<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;

class BookingService
{
    public function __construct(
        private readonly SlotFinder $slots,
        private readonly FeedFetcher $feeds,
    ) {}

    /**
     * @param  array<string, mixed>  $guest
     * @return array{booking: Booking, token: string}
     */
    public function book(EventType $type, CarbonImmutable $startUtc, array $guest, ?CarbonImmutable $now = null): array
    {
        $this->ensureFreeEvent($type);
        GuestValidation::validate($type, $guest);
        Schedule::current();
        if (Feed::query()->where('active', true)->exists()) {
            $this->feeds->refreshStale(60);
        }

        return DB::transaction(function () use ($type, $startUtc, $guest, $now): array {
            $schedule = Schedule::lockCurrent();
            $type = EventType::query()->find($type->id) ?? throw new SlotTakenException;
            $this->ensureFreeEvent($type);
            $guest = GuestValidation::validate($type, $guest);
            $result = $this->reserve($type, $startUtc, [
                'name' => $guest['name'],
                'email' => $guest['email'],
                'timezone' => $guest['timezone'] ?? $schedule->timezone,
                'meta' => ['answers' => $guest['answers'] ?? [], 'source' => 'native'],
            ], $now);

            if ($type->requires_confirmation) {
                BookingRequested::dispatch($result['booking'], []);
            } else {
                BookingMade::dispatch($result['booking'], []);
            }

            $this->notify($result['booking'], $type, $result['token']);

            return $result;
        });
    }

    public function cancel(Booking $b, ?CarbonImmutable $now = null): void
    {
        DB::transaction(function () use ($b, $now): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;
            $now ??= CarbonImmutable::now();

            if (! $this->canManage($booking, $now) || $type === null) {
                throw new CancelNotAllowedException;
            }

            $this->close($booking, Booking::STATUS_CANCELLED, $now);
            BookingCancelled::dispatch($booking, []);
            $this->notifyCancellation($booking, $type);
        });
    }

    public function cancelByHost(Booking $b): void
    {
        DB::transaction(function () use ($b): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;

            if ($type === null || ! $booking->isNative() || $booking->isCancelled()
                || ! in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED], true)) {
                throw new CancelNotAllowedException;
            }

            $this->close($booking, Booking::STATUS_CANCELLED, CarbonImmutable::now());
            BookingCancelled::dispatch($booking, []);
            $this->notifyCancellation($booking, $type);
        });
    }

    /** @return array{booking: Booking, token: string} */
    public function reschedule(Booking $b, CarbonImmutable $newStartUtc, ?CarbonImmutable $now = null): array
    {
        Schedule::current();
        if (Feed::query()->where('active', true)->exists()) {
            $this->feeds->refreshStale(60);
        }

        return DB::transaction(function () use ($b, $newStartUtc, $now): array {
            Schedule::lockCurrent();
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;
            $now ??= CarbonImmutable::now();

            if (! $this->canManage($booking, $now) || $type === null) {
                throw new CancelNotAllowedException;
            }

            $this->ensureFreeEvent($type);
            $this->close($booking, Booking::STATUS_CANCELLED, $now);
            $result = $this->reserve($type, $newStartUtc, [
                'name' => $booking->name,
                'email' => $booking->email,
                'timezone' => $booking->timezone,
                'meta' => array_replace($booking->meta ?? [], ['moved_from' => $booking->external_id]),
            ], $now);

            BookingRescheduled::dispatch($result['booking'], [], $booking->external_id);
            $this->notifyCancellation($booking, $type);
            $this->notify($result['booking'], $type, $result['token']);

            return $result;
        });
    }

    public function confirm(Booking $b): void
    {
        $this->decide($b, true);
    }

    public function reject(Booking $b): void
    {
        $this->decide($b, false);
    }

    public function findByToken(string $token): ?Booking
    {
        return Booking::query()->where('token_hash', hash('sha256', $token))->first();
    }

    public function canManage(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        $type = $booking->eventType;

        return $type !== null && $booking->cancelled_at === null
            && in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_REQUESTED, Booking::STATUS_RESCHEDULED], true)
            && $booking->scheduled_at !== null
            && $booking->scheduled_at->subHours($type->cancel_cutoff_hours) > ($now ?? CarbonImmutable::now());
    }

    private function decide(Booking $b, bool $confirm): void
    {
        DB::transaction(function () use ($b, $confirm): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;

            if ($type === null || $booking->status !== Booking::STATUS_REQUESTED || $booking->isCancelled()) {
                return;
            }

            if ($confirm) {
                $booking->update(['status' => Booking::STATUS_BOOKED]);
                BookingMade::dispatch($booking, []);
                $this->notify($booking, $type, null);

                return;
            }

            $this->close($booking, Booking::STATUS_REJECTED, CarbonImmutable::now());
            BookingCancelled::dispatch($booking, []);
            $this->notifyCancellation($booking, $type);
        });
    }

    private function lockBooking(Booking $booking): Booking
    {
        $query = Booking::query()->whereKey($booking->getKey());
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->toBase()->update(['id' => DB::raw('id')]);
        }

        return $query->lockForUpdate()->firstOrFail();
    }

    private function ensureFreeEvent(EventType $type): void
    {
        if ($type->price_cents !== null) {
            throw new LogicException('paid event types need statamic-payments');
        }
    }

    /**
     * @param  array<string, mixed>  $guest
     * @return array{booking: Booking, token: string}
     */
    private function reserve(EventType $type, CarbonImmutable $start, array $guest, ?CarbonImmutable $now): array
    {
        if (! $this->slots->isFree($type, $start, $now)) {
            throw new SlotTakenException;
        }

        $token = Str::random(40);
        $booking = Booking::query()->create($guest + [
            'endpoint' => Str::substr('native:'.$type->handle, 0, 64),
            'external_id' => (string) Str::uuid(),
            'event_type_id' => $type->id,
            'scheduled_at' => $start->utc(),
            'duration_minutes' => $type->duration_minutes,
            'meeting_url' => $type->location_type === 'link' ? $type->location_value : null,
            'status' => $type->requires_confirmation ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED,
            'token_hash' => hash('sha256', $token),
        ]);

        return ['booking' => $booking, 'token' => $token];
    }

    private function close(Booking $booking, string $status, CarbonImmutable $now): void
    {
        $booking->update([
            'status' => $status,
            'cancelled_at' => $now->utc(),
        ]);
    }

    private function notify(Booking $booking, EventType $type, ?string $token): void
    {
        DB::afterCommit(function () use ($booking, $type, $token): void {
            $host = $this->hostEmail();
            $manageUrl = $token === null ? null : route('statamic-booking.native.manage', ['token' => $token]);

            Mail::to($booking->email)->locale(app()->getLocale())->queue(new BookingConfirmationMail($booking, $type, $host, $manageUrl));

            if ($host !== null) {
                Mail::to($host)->locale(app()->getLocale())->queue(new HostNotificationMail($booking, $type));
            }
        });
    }

    private function notifyCancellation(Booking $booking, EventType $type): void
    {
        DB::afterCommit(function () use ($booking, $type): void {
            $host = $this->hostEmail();
            $mail = new BookingCancelledMail($booking, $type, $host);
            Mail::to($booking->email)->locale(app()->getLocale())->queue(clone $mail);

            if ($host !== null) {
                Mail::to($host)->locale(app()->getLocale())->queue($mail);
            }
        });
    }

    private function hostEmail(): ?string
    {
        $email = trim((string) config('statamic-booking.native.host_email'));
        if ($email !== '') {
            return $email;
        }

        once(fn () => Log::warning('statamic-booking: native.host_email is empty.'));

        return null;
    }
}

<?php

namespace Goldnead\StatamicBooking\Native;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Integrations\Coaching\CoachingBridge;
use Goldnead\StatamicBooking\Integrations\Payments\PaymentsBridge;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class BookingService
{
    public function __construct(
        private readonly SlotFinder $slots,
        private readonly FeedFetcher $feeds,
    ) {}

    /**
     * @param  array<string, mixed>  $guest
     * @return array{booking: Booking, token: string, checkout_url: string|null}
     */
    public function book(EventType $type, CarbonImmutable $startUtc, array $guest, ?CarbonImmutable $now = null): array
    {
        $validated = GuestValidation::validate($type, $guest);
        CoachingBridge::requireCredit($type, $validated['email']);
        Schedule::current();
        if (Feed::query()->where('active', true)->exists()) {
            $this->feeds->refreshStale(60);
        }

        [$type, $result] = DB::transaction(function () use ($type, $startUtc, $guest, $now): array {
            $schedule = Schedule::lockCurrent();
            $type = EventType::query()->find($type->id) ?? throw new SlotTakenException;
            $paid = $type->price_cents !== null;
            if ($paid && ! PaymentsBridge::available()) {
                throw new LogicException('paid event types need statamic-payments');
            }

            $guest = GuestValidation::validate($type, $guest);
            $result = $this->reserve($type, $startUtc, [
                'name' => $guest['name'],
                'email' => $guest['email'],
                'timezone' => $guest['timezone'] ?? $schedule->timezone,
                'meta' => ['answers' => $guest['answers'] ?? [], 'source' => 'native'],
            ], $now, $paid);

            return [$type, $result];
        });

        if ($result['booking']->status !== Booking::STATUS_HELD) {
            $this->announce($result['booking'], $type, $result['token']);
        }

        $result['checkout_url'] = null;
        if ($result['booking']->status === Booking::STATUS_HELD) {
            try {
                $result['checkout_url'] = PaymentsBridge::start($type, $result['booking'], $this->checkoutReturnUrl($type, $result['token']));
            } catch (CheckoutRefusedException $e) {
                $this->releaseHold($result['booking']->external_id, 'checkout_refused');

                throw $e;
            } catch (Throwable $e) {
                $this->releaseHold($result['booking']->external_id, 'checkout_failed');

                throw $e;
            }
        }

        return $result;
    }

    public function paymentPaid(string $externalId, int|string $paymentId): void
    {
        Schedule::current();

        DB::transaction(function () use ($externalId, $paymentId): void {
            Schedule::lockCurrent();
            $booking = $this->lockNativeBooking($externalId);
            $type = $booking?->eventType;
            if ($booking === null || $type === null) {
                return;
            }

            $meta = $booking->meta ?? [];
            if (isset($meta['payment_id'])) {
                $this->recordDuplicatePayment($booking, $type, $paymentId);

                return;
            }

            $released = $booking->isExpiredHold();
            if ($booking->status !== Booking::STATUS_HELD && ! $released) {
                return;
            }

            $now = CarbonImmutable::now();
            $past = $booking->scheduled_at !== null && $booking->scheduled_at < $now;
            if ($past) {
                $meta['conflict'] = 'past';
                Log::warning('statamic-booking: payment received for an appointment in the past.', [
                    'booking_external_id' => $externalId,
                    'payment_id' => $paymentId,
                ]);
            } elseif (($released || $booking->hold_expires_at <= $now) && $this->slots->overlapsBooking($booking, $type, $now)) {
                $meta['conflict'] = true;
                Log::warning('statamic-booking: payment received for a slot occupied after the hold expired.', [
                    'booking_external_id' => $externalId,
                    'payment_id' => $paymentId,
                ]);
            }

            $encryptedToken = $meta['checkout_manage_token'] ?? null;
            $token = null;
            if (is_string($encryptedToken)) {
                try {
                    $token = Crypt::decryptString($encryptedToken);
                } catch (DecryptException) {
                    Log::warning('statamic-booking: could not recover the checkout manage link.', ['booking_external_id' => $externalId]);
                }
            }
            unset($meta['checkout_manage_token'], $meta['reason']);
            $meta['payment_id'] = $paymentId;
            $booking->update([
                'status' => $type->requires_confirmation && ! isset($meta['conflict']) ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED,
                'cancelled_at' => null,
                'hold_expires_at' => null,
                'meta' => $meta,
            ]);
            $this->announce($booking, $type, $token);
        });
    }

    private function recordDuplicatePayment(Booking $booking, EventType $type, int|string $paymentId): void
    {
        $meta = $booking->meta ?? [];
        $duplicates = $meta['duplicate_payment_ids'] ?? [];
        if ((string) $meta['payment_id'] === (string) $paymentId || in_array((string) $paymentId, array_map('strval', $duplicates), true)) {
            return;
        }

        $meta['duplicate_payment_ids'][] = $paymentId;
        $booking->update(['meta' => $meta]);
        Log::warning('statamic-booking: another payment received for the same booking.', [
            'booking_external_id' => $booking->external_id,
            'payment_id' => $paymentId,
            'original_payment_id' => $meta['payment_id'],
        ]);

        $this->afterCommitForBrand($booking, function () use ($booking, $type, $paymentId): void {
            $host = $this->hostEmail();
            if ($host !== null) {
                app(BookingMailer::class)->queue($booking, $host, new HostNotificationMail($booking, $type, $paymentId));
            }
        });
    }

    public function paymentRefunded(string $externalId, int|string $paymentId): void
    {
        DB::transaction(function () use ($externalId, $paymentId): void {
            $booking = $this->lockNativeBooking($externalId);
            if ($booking === null || (string) ($booking->meta['payment_id'] ?? '') !== (string) $paymentId) {
                return;
            }

            $meta = $booking->meta ?? [];
            unset($meta['refund_due']);
            $meta['refunded'] = true;
            $booking->update(['meta' => $meta]);
        });
    }

    public function releaseExpiredHolds(): void
    {
        $now = CarbonImmutable::now();

        foreach (Booking::query()->where('status', Booking::STATUS_HELD)
            ->whereNotNull('event_type_id')->where('hold_expires_at', '<=', UtcDateTime::format($now))->lazyById() as $booking) {
            $this->releaseHold($booking->external_id, 'hold_expired', $now);
        }
    }

    public function releaseHold(string $externalId, string $reason, ?CarbonImmutable $expiredAt = null): void
    {
        DB::transaction(function () use ($externalId, $reason, $expiredAt): void {
            $booking = $this->lockNativeBooking($externalId);
            if ($booking === null || $booking->status !== Booking::STATUS_HELD
                || ($expiredAt !== null && ($booking->hold_expires_at === null || $booking->hold_expires_at > $expiredAt))
                || PaymentsBridge::hasPaid($externalId)) {
                return;
            }

            $meta = $booking->meta ?? [];
            unset($meta['checkout_manage_token']);
            $meta['reason'] = $reason;
            $booking->update([
                'status' => Booking::STATUS_EXPIRED,
                'cancelled_at' => null,
                'hold_expires_at' => null,
                'meta' => $meta,
            ]);
        });
    }

    private function lockNativeBooking(string $externalId): ?Booking
    {
        $query = Booking::query()->where('external_id', $externalId)->whereNotNull('event_type_id');
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->toBase()->update(['id' => DB::raw('id')]);
        }

        return $query->lockForUpdate()->first();
    }

    private function announce(Booking $booking, EventType $type, ?string $token): void
    {
        if ($booking->status === Booking::STATUS_REQUESTED) {
            BookingRequested::dispatch($booking, []);
        } else {
            BookingMade::dispatch($booking, []);
        }

        $this->notify($booking, $type, $token);
    }

    public function cancel(Booking $b, ?CarbonImmutable $now = null): void
    {
        DB::transaction(function () use ($b, $now): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;
            $now ??= CarbonImmutable::now();

            if (! $this->canCancel($booking, $now) || $type === null) {
                throw new CancelNotAllowedException;
            }

            $this->markRefundDue($booking);
            $this->close($booking, Booking::STATUS_CANCELLED, $now);
            BookingCancelled::dispatch($booking, byGuest: true);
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

            $this->markRefundDue($booking);
            $this->close($booking, Booking::STATUS_CANCELLED, CarbonImmutable::now());
            BookingCancelled::dispatch($booking, []);
            $this->notifyCancellation($booking, $type, tellGuestAboutRefund: true);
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

            if ($type->price_cents !== null || isset($booking->meta['payment_id'])) {
                throw new CancelNotAllowedException;
            }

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

    public function canCancel(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        return $this->canManage($booking, $now, forCancellation: true);
    }

    public function canManage(Booking $booking, ?CarbonImmutable $now = null, bool $forCancellation = false): bool
    {
        $hours = $this->managementCutoffHours($booking, $forCancellation);
        $now ??= CarbonImmutable::now();

        return $hours !== null && $booking->scheduled_at?->subHours($hours) > $now
            && ($forCancellation || ! $this->missesCoachingMoveDeadline($booking, $now));
    }

    public function managementCutoffHours(Booking $booking, bool $forCancellation = false): ?int
    {
        $type = $booking->eventType;
        if ($type === null || $booking->cancelled_at !== null || $booking->scheduled_at === null
            || ! in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_REQUESTED, Booking::STATUS_RESCHEDULED], true)) {
            return null;
        }

        return $forCancellation && CoachingBridge::noticeHours($type, $booking) !== null ? 0 : $type->cancel_cutoff_hours;
    }

    public function missesCoachingMoveDeadline(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        $type = $booking->eventType;
        $noticeHours = $type === null ? null : CoachingBridge::noticeHours($type, $booking);

        return $noticeHours !== null && $booking->scheduled_at !== null
            && $booking->scheduled_at->subHours(max($type->cancel_cutoff_hours, $noticeHours)) < ($now ?? CarbonImmutable::now());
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

            $this->markRefundDue($booking);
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

    /**
     * @param  array<string, mixed>  $guest
     * @return array{booking: Booking, token: string}
     */
    private function reserve(EventType $type, CarbonImmutable $start, array $guest, ?CarbonImmutable $now, bool $hold = false): array
    {
        if (! $this->slots->isFree($type, $start, $now)) {
            throw new SlotTakenException;
        }

        $token = Str::random(40);
        if ($hold) {
            $guest['meta']['checkout_manage_token'] = Crypt::encryptString($token);
            $guest['status'] = Booking::STATUS_HELD;
            $guest['hold_expires_at'] = ($now ?? CarbonImmutable::now())->utc()
                ->addMinutes((int) config('statamic-booking.native.hold_minutes', 15));
        }

        if (! isset($guest['meta']['brand_id']) && BrandContext::multiBrandEnabled()) {
            $guest['meta']['brand_id'] = BrandContext::currentId();
        }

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

    private function markRefundDue(Booking $booking): void
    {
        if (isset($booking->meta['payment_id']) && ! ($booking->meta['refunded'] ?? false)) {
            $booking->meta = array_replace($booking->meta, ['refund_due' => true]);
        }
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
        $this->afterCommitForBrand($booking, function () use ($booking, $type, $token): void {
            $host = $this->hostEmail();
            $manageUrl = $token === null ? null : $this->manageUrl($token);

            $mailer = app(BookingMailer::class);
            if ($booking->email !== null) {
                $mailer->queue($booking, $booking->email, new BookingConfirmationMail($booking, $type, $host, $manageUrl));
            }

            if ($host !== null) {
                $mailer->queue($booking, $host, new HostNotificationMail($booking, $type));
            }
        });
    }

    private function notifyCancellation(Booking $booking, EventType $type, bool $tellGuestAboutRefund = false): void
    {
        $this->afterCommitForBrand($booking, function () use ($booking, $type, $tellGuestAboutRefund): void {
            $host = $this->hostEmail();
            $mailer = app(BookingMailer::class);
            if ($booking->email !== null) {
                $mailer->queue($booking, $booking->email, new BookingCancelledMail(
                    $booking, $type, $host,
                    guestRefundDue: ($tellGuestAboutRefund || $booking->status === Booking::STATUS_REJECTED) && (bool) ($booking->meta['refund_due'] ?? false),
                ));
            }

            if ($host !== null) {
                $mailer->queue($booking, $host, new BookingCancelledMail($booking, $type, $host, (bool) ($booking->meta['refund_due'] ?? false)));
            }
        });
    }

    private function afterCommitForBrand(Booking $booking, \Closure $callback): void
    {
        DB::afterCommit(function () use ($booking, $callback): void {
            $brandId = $booking->meta['brand_id'] ?? null;
            if (is_int($brandId) && BrandContext::multiBrandEnabled()) {
                BrandContext::runFor($brandId, $callback);

                return;
            }

            $callback();
        });
    }

    /** The payer's browser returns here. For coaching the manage link would open the booked student's credit to whoever typed the email, so it goes by mail only. */
    private function checkoutReturnUrl(EventType $type, string $token): string
    {
        return CoachingBridge::enabled($type)
            ? route('statamic-booking.native.booked')
            : $this->manageUrl($token);
    }

    private function manageUrl(string $token): string
    {
        return route('statamic-booking.native.manage', ['token' => $token]);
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

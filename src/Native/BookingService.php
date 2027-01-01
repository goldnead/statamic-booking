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
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\Calendars\ExternalCalendars;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\Conference\ImmediateAttempt;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingMail;
use Goldnead\StatamicBooking\Native\Mail\BookingProposedMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
    public function book(EventType $type, CarbonImmutable $startUtc, array $guest, ?CarbonImmutable $now = null, mixed $duration = null, ?string $once = null): array
    {
        $type->forDuration($duration);
        $validated = GuestValidation::validate($type, $guest);
        CoachingBridge::requireCredit($type, $validated['email']);
        $this->prepareAvailability();

        [$type, $result] = DB::transaction(function () use ($type, $startUtc, $guest, $now, $duration, $once): array {
            Schedule::lockCurrent();
            $type = (EventType::query()->find($type->id) ?? throw new SlotTakenException)->forDuration($duration);
            $link = null;
            $now ??= CarbonImmutable::now();
            if ($once !== null) {
                $link = SingleLink::forToken($once)->lockForUpdate()->first();
                if ($link === null || $link->event_type_id !== $type->id || ! $type->active) {
                    throw new SingleLinkUnavailableException;
                }
                if (($status = $link->status($now)) !== 'open') {
                    throw new SingleLinkUnavailableException($status);
                }
            }

            $paid = $type->price_cents !== null;
            if ($paid && ! PaymentsBridge::available()) {
                throw new LogicException('paid event types need statamic-payments');
            }

            $guest = GuestValidation::validate($type, $guest);
            $this->assertBelowOpenLimit($guest['email'], $now);
            $meta = ['answers' => $guest['answers'] ?? [], 'source' => 'native'];
            if ($link !== null) {
                $meta['single_link_id'] = $link->id;
            }
            $result = $this->reserve($type, $startUtc, [
                'name' => $guest['name'],
                'email' => $guest['email'],
                'timezone' => $guest['timezone'] ?? Schedule::forHost($type->resolveHost())->timezone,
                'meta' => $meta,
            ], $now, $paid, $guest['language'] ?? null);

            $link?->update(['used_at' => $now, 'booking_external_id' => $result['booking']->external_id]);

            return [$type, $result];
        });

        if ($result['booking']->status !== Booking::STATUS_HELD) {
            $this->announce($result['booking'], $type, $result['token']);
            ExternalCalendars::booking($result['booking']);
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

    /**
     * The form is public, so anyone can type any address. Without a cap one
     * script fills the calendar with future appointments under one name. Runs
     * under the schedule lock, so two parallel requests cannot both slip under.
     */
    private function assertBelowOpenLimit(string $email, ?CarbonImmutable $now): void
    {
        $max = (int) config('statamic-booking.native.max_open_per_email', 3);
        if ($max <= 0) {
            return;
        }

        $open = Booking::query()
            ->where('endpoint', 'like', 'native:%')
            ->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])
            ->whereIn('status', [Booking::STATUS_BOOKED, Booking::STATUS_REQUESTED, Booking::STATUS_HELD, Booking::STATUS_RESCHEDULED])
            ->whereNull('cancelled_at')
            ->where('scheduled_at', '>', UtcDateTime::format($now ?? CarbonImmutable::now()))
            ->count();

        if ($open >= $max) {
            throw new TooManyOpenBookingsException;
        }
    }

    public function paymentPaid(string $externalId, int|string $paymentId): void
    {
        Schedule::ensureLockRow();

        DB::transaction(function () use ($externalId, $paymentId): void {
            Schedule::lockCurrent();
            $booking = $this->lockNativeBooking($externalId);
            $type = $booking?->eventType;
            if ($booking === null || $type === null) {
                $this->paymentProblem($externalId, $paymentId, $booking === null ? 'not_found' : 'no_type', $booking);

                return;
            }

            $meta = $booking->meta ?? [];
            if (isset($meta['payment_id'])) {
                $this->recordDuplicatePayment($booking, $type, $paymentId);

                return;
            }

            $released = $booking->isExpiredHold();
            if ($booking->status !== Booking::STATUS_HELD && ! $released) {
                $this->paymentProblem($externalId, $paymentId, 'status='.$booking->status, $booking);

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
            } elseif (($released || $booking->hold_expires_at <= $now) && ($this->slots->overlapsBooking($booking, $type, $now) || $this->sessionIsGoneOrFull($booking, $now))) {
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
                'status' => $booking->snapshot($type)?->requires_confirmation && ! isset($meta['conflict']) ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED,
                'cancelled_at' => null,
                'hold_expires_at' => null,
                'meta' => $meta,
            ]);
            // Eine verspätete Zahlung zählt weiterhin. Ein bereits erneut
            // eingelöster oder gelöschter Link gehört dem neueren Vorgang.
            if ($released && isset($meta['single_link_id'])) {
                SingleLink::query()->whereKey($meta['single_link_id'])->whereNull('used_at')->update([
                    'used_at' => UtcDateTime::format($now),
                    'booking_external_id' => $externalId,
                ]);
            }
            $this->announce($booking, $type, $token);
            ExternalCalendars::booking($booking);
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
            $host = $this->hostEmail($booking, $type);
            if ($host !== null) {
                $this->queueMail($booking, $host, new HostNotificationMail($booking, $type, $paymentId));
            }
        });
    }

    public function paymentRefunded(string $externalId, int|string $paymentId): void
    {
        Schedule::ensureLockRow();
        DB::transaction(function () use ($externalId, $paymentId): void {
            Schedule::lockCurrent();
            $booking = $this->lockNativeBooking($externalId);
            if ($booking === null || (string) ($booking->meta['payment_id'] ?? '') !== (string) $paymentId) {
                $this->paymentProblem($externalId, $paymentId, $booking === null ? 'not_found' : 'payment_mismatch', $booking);

                return;
            }

            $meta = $booking->meta ?? [];
            unset($meta['refund_due']);
            $meta['refunded'] = true;
            $booking->update(['meta' => $meta]);
        });
    }

    /**
     * A payment event that changed nothing. Without a trace the money is paid
     * and nobody can say why the booking did not move, so the reason goes to the
     * log and, where a booking exists, onto the booking.
     */
    private function paymentProblem(string $externalId, int|string $paymentId, string $reason, ?Booking $booking): void
    {
        Log::warning('statamic-booking: payment event ignored.', [
            'booking_external_id' => $externalId,
            'payment_id' => $paymentId,
            'reason' => $reason,
        ]);

        if ($booking !== null) {
            $meta = $booking->meta ?? [];
            $meta['payment_problem'] = $reason;
            $booking->update(['meta' => $meta]);
        }
    }

    /**
     * One broken booking must not keep the others held, so a failure is
     * reported and the run goes on with the next one.
     *
     * @return array{released: int, failed: int}
     */
    public function releaseExpiredHolds(): array
    {
        $now = CarbonImmutable::now();
        $released = 0;
        $failed = 0;

        foreach (Booking::query()->where('status', Booking::STATUS_HELD)
            ->whereNotNull('event_type_id')->where('hold_expires_at', '<=', UtcDateTime::format($now))->lazyById() as $booking) {
            try {
                if ($this->releaseHold($booking->external_id, 'hold_expired', $now)) {
                    $released++;
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        foreach (Booking::query()->where('status', Booking::STATUS_REQUESTED)
            ->where('meta->proposals_expire_at', '<=', UtcDateTime::format($now))->lazyById() as $booking) {
            try {
                $reason = __('statamic-booking::native.proposals_expired', [], Language::forBooking($booking));
                if ($this->decide($booking, false, $reason, expiredAt: $now)) {
                    $released++;
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return compact('released', 'failed');
    }

    /** Whether the hold was released. False when it was paid, taken or already gone. */
    public function releaseHold(string $externalId, string $reason, ?CarbonImmutable $expiredAt = null): bool
    {
        return DB::transaction(function () use ($externalId, $reason, $expiredAt): bool {
            $booking = $this->lockNativeBooking($externalId);
            if ($booking === null || $booking->status !== Booking::STATUS_HELD
                || ($expiredAt !== null && ($booking->hold_expires_at === null || $booking->hold_expires_at > $expiredAt))
                || PaymentsBridge::hasPaid($externalId)) {
                return false;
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

            if (isset($meta['single_link_id'])) {
                SingleLink::query()->whereKey($meta['single_link_id'])->where('booking_external_id', $externalId)->update([
                    'used_at' => null,
                    'booking_external_id' => null,
                ]);
            }

            return true;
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

    public function cancel(Booking $b, ?CarbonImmutable $now = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($b, $now, $reason): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;
            $now ??= CarbonImmutable::now();

            if (! $this->canCancel($booking, $now) || $type === null) {
                throw new CancelNotAllowedException;
            }

            $this->closeByGuest($booking, $type, $now, $reason);
        });
    }

    public function canDeclineProposals(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        return $booking->isNative() && ! $booking->isCancelled() && $booking->status === Booking::STATUS_REQUESTED
            && $booking->eventType !== null && ! empty($booking->meta['proposals'])
            && ($booking->meta['proposals_expire_at'] ?? '') > UtcDateTime::format($now ?? CarbonImmutable::now());
    }

    public function declineProposals(Booking $b, string $token): void
    {
        DB::transaction(function () use ($b, $token): void {
            $booking = $this->lockBooking($b);
            $now = CarbonImmutable::now();
            $type = $booking->eventType;
            if ($type === null || ! $this->canDeclineProposals($booking, $now)
                || ! hash_equals((string) $booking->token_hash, hash('sha256', $token))) {
                throw new CancelNotAllowedException;
            }

            $reason = __('statamic-booking::native.proposals_declined_reason', [], Language::forBooking($booking));
            $this->closeByGuest($booking, $type, $now, $reason);
        });
    }

    private function closeByGuest(Booking $booking, EventType $type, CarbonImmutable $now, ?string $reason): void
    {
        $this->markRefundDue($booking);
        $this->storeCancelReason($booking, $reason);
        $this->close($booking, Booking::STATUS_CANCELLED, $now);
        BookingCancelled::dispatch($booking, byGuest: true);
        $this->notifyCancellation($booking, $type);
        ExternalCalendars::booking($booking);
    }

    public function cancelByHost(Booking $b, ?string $reason = null): void
    {
        DB::transaction(function () use ($b, $reason): void {
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;

            if ($type === null || ! $booking->isNative() || $booking->isCancelled()
                || ! in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED], true)) {
                throw new CancelNotAllowedException;
            }

            $this->markRefundDue($booking);
            $this->storeCancelReason($booking, $reason);
            $this->close($booking, Booking::STATUS_CANCELLED, CarbonImmutable::now());
            BookingCancelled::dispatch($booking, []);
            $this->notifyCancellation($booking, $type, tellGuestAboutRefund: true);
            ExternalCalendars::booking($booking);
        });
    }

    /** @return array{booking: Booking, token: string} */
    public function reschedule(Booking $b, CarbonImmutable $newStartUtc, ?CarbonImmutable $now = null): array
    {
        $this->prepareAvailability();

        return DB::transaction(function () use ($b, $newStartUtc, $now): array {
            Schedule::lockCurrent();
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;
            $now ??= CarbonImmutable::now();

            if (! $this->canManage($booking, $now) || $type === null) {
                throw new CancelNotAllowedException;
            }

            // A paid booking is not moved (money path: cancel and refund instead of a chain of rows).
            if ($this->isPaid($booking)) {
                throw new CancelNotAllowedException;
            }

            $type = $booking->snapshot($type) ?? $type;
            if ($booking->duration_minutes !== null && $type->duration_minutes !== $booking->duration_minutes) {
                // Without a snapshot the event type comes live: a copy with the duration of the old booking, the model stays untouched.
                $type = (clone $type)->forceFill(['duration_minutes' => $booking->duration_minutes]);
            }
            if ($booking->type_snapshot !== null) {
                // A booking made before video providers existed keeps "none", whatever the event type says today.
                $type->conference_provider = $booking->type_snapshot['conference_provider'] ?? null;
            }
            $this->close($booking, Booking::STATUS_CANCELLED, $now);

            // Only a Zoom meeting moves with the appointment (same link, new time). A Meet or Teams link belongs to
            // the calendar event, which is a new one for the new row: it gets its own link.
            $keepsMeeting = Conference::provider($booking) === Conference::ZOOM && isset(Conference::state($booking)['id']);
            $meta = array_replace($booking->meta ?? [], ['moved_from' => $booking->external_id]);
            if (! $keepsMeeting) {
                unset($meta['conference']);
            }
            $snapshot = $booking->type_snapshot === null ? [] : [
                // A booking without a meeting of its own (still pending or failed) starts afresh on the new row.
                'meeting_url' => Conference::provider($booking) !== null && ! $keepsMeeting ? null : $booking->meeting_url,
                'type_snapshot' => $booking->type_snapshot,
            ];
            $result = $this->reserve($type, $newStartUtc, [
                'name' => $booking->name,
                'email' => $booking->email,
                'timezone' => $booking->timezone,
                'meta' => $meta,
            ] + $snapshot, $now, language: Language::forBooking($booking));

            $oldMeta = $booking->meta ?? [];
            if ($keepsMeeting) {
                // The meeting now belongs to the new row: the old one must not delete it when it is closed.
                unset($oldMeta['conference']);
            }
            // The link of a meeting the provider made for this appointment goes with it: a Zoom meeting now belongs to the new
            // row, a Meet or Teams link dies with the old event. The closed row must not keep showing it. A fixed link stays.
            $dropsLink = Conference::provider($booking) !== null && $booking->meeting_url !== null;
            if ($oldMeta !== ($booking->meta ?? []) || $dropsLink) {
                $booking->update(['meta' => $oldMeta] + ($dropsLink ? ['meeting_url' => null] : []));
            }

            BookingRescheduled::dispatch($result['booking'], [], $booking->external_id, $booking->scheduled_at);
            $this->notifyCancellation($booking, $type);
            $this->notify($result['booking'], $type, $result['token']);
            // The old row is closed and the new one receives its own calendar event.
            ExternalCalendars::booking($booking);
            ExternalCalendars::booking($result['booking']);

            return $result;
        });
    }

    public function confirm(Booking $b): void
    {
        $this->decide($b, true);
    }

    public function reject(Booking $b, ?string $reason = null): void
    {
        $this->decide($b, false, $reason);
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

        return $forCancellation && CoachingBridge::noticeHours($type, $booking) !== null ? 0 : $booking->snapshot($type)?->cancel_cutoff_hours;
    }

    /** A booking with a price (as it was made) or a payment. A guest cannot move it by himself, only cancel it. */
    public function isPaid(Booking $booking): bool
    {
        return $booking->snapshot()?->price_cents !== null || isset($booking->meta['payment_id']);
    }

    public function missesCoachingMoveDeadline(Booking $booking, ?CarbonImmutable $now = null): bool
    {
        $type = $booking->eventType;
        $noticeHours = $type === null ? null : CoachingBridge::noticeHours($type, $booking);

        return $noticeHours !== null && $booking->scheduled_at !== null
            && $booking->scheduled_at->subHours(max($booking->snapshot($type)->cancel_cutoff_hours ?? 0, $noticeHours)) < ($now ?? CarbonImmutable::now());
    }

    public function proposalType(Booking $booking): ?EventType
    {
        $live = $booking->eventType;
        if (! $booking->isNative() || $booking->isCancelled() || $booking->status !== Booking::STATUS_REQUESTED
            || ! $live?->active || $live->isGroup() || $live->isCollective()
            || $booking->session_id !== null || $this->isPaid($booking)) {
            return null;
        }

        $type = $booking->snapshot($live) ?? $live;

        return (clone $type)->forceFill(['duration_minutes' => $booking->duration_minutes ?? $type->duration_minutes]);
    }

    /** @param list<CarbonImmutable> $starts */
    public function propose(Booking $b, array $starts, ?string $note = null): void
    {
        $values = array_map(fn (CarbonImmutable $start) => $start->utc()->toIso8601ZuluString(), $starts);
        if (count($values) < 1 || count($values) > 3 || count(array_unique($values)) !== count($values)) {
            throw ValidationException::withMessages(['starts' => __('statamic-booking::native.proposal_choices')]);
        }

        $this->prepareAvailability();
        DB::transaction(function () use ($b, $starts, $values, $note): void {
            Schedule::lockCurrent();
            $booking = $this->lockBooking($b);
            $type = $this->proposalType($booking);
            $now = CarbonImmutable::now();
            foreach ($starts as $start) {
                if ($type === null || $start->equalTo($booking->scheduled_at) || ! $this->slots->isFree($type, $start, $now, $booking)) {
                    throw ValidationException::withMessages(['starts' => __('statamic-booking::native.slot_taken')]);
                }
            }

            $token = Str::random(40);
            $booking->update([
                'token_hash' => hash('sha256', $token),
                'meta' => array_replace($booking->meta ?? [], [
                    'proposals' => $values,
                    'proposals_expire_at' => UtcDateTime::format($now->addHours(max(1, (int) config('statamic-booking.native.proposal_hold_hours', 48)))),
                    'proposal_host_ids' => [$type->resolveHost()->id],
                ]),
            ]);

            ExternalCalendars::booking($booking);
            $this->afterCommitForBrand($booking, function () use ($booking, $token, $note): void {
                if ($booking->email !== null) {
                    $this->queueMail($booking, $booking->email, new BookingProposedMail($booking, $booking->eventType, $token, $this->cleanReason($note)));
                }
            });
        });
    }

    public function proposalStart(Booking $booking, int $choice, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $value = $booking->meta['proposals'][$choice] ?? null;
        if ($this->proposalType($booking) === null || $value === null
            || ($booking->meta['proposals_expire_at'] ?? '') <= UtcDateTime::format($now)) {
            return null;
        }

        $start = CarbonImmutable::parse($value);

        return $start > $now ? $start : null;
    }

    public function acceptProposal(Booking $b, string $token, int $choice): string
    {
        $this->prepareAvailability();

        return DB::transaction(function () use ($b, $token, $choice): string {
            Schedule::lockCurrent();
            $booking = $this->lockBooking($b);
            $now = CarbonImmutable::now();
            $type = $this->proposalType($booking);
            $start = $this->proposalStart($booking, $choice, $now);
            if ($type === null || $start === null || ! hash_equals((string) $booking->token_hash, hash('sha256', $token))) {
                throw new SlotTakenException;
            }

            // The notice period applied when the host offered the slot. The guest can take it until it starts.
            $type->min_notice_minutes = 0;
            $session = $this->reserveSlot($type, $start, $now, $booking->email, $booking);
            $this->clearProposals($booking);
            $booking->update([
                'scheduled_at' => $start,
                'host_id' => $type->resolveHost()->id,
                'session_id' => $session?->id,
            ]);
            $this->assignCollectiveHosts($booking, $type, $start, $now);

            return $this->confirmRequest($booking, $booking->eventType);
        });
    }

    private function decide(Booking $b, bool $confirm, ?string $reason = null, ?CarbonImmutable $expiredAt = null): bool
    {
        if ($confirm) {
            Schedule::ensureLockRow();
        }

        return DB::transaction(function () use ($b, $confirm, $reason, $expiredAt): bool {
            if ($confirm) {
                Schedule::lockCurrent();
            }
            $booking = $this->lockBooking($b);
            $type = $booking->eventType;

            if ($type === null || $booking->status !== Booking::STATUS_REQUESTED || $booking->isCancelled()
                || ($expiredAt !== null && (! isset($booking->meta['proposals_expire_at'])
                    || $booking->meta['proposals_expire_at'] > UtcDateTime::format($expiredAt)))) {
                return false;
            }

            if ($confirm && isset($booking->meta['proposals'])) {
                $now = CarbonImmutable::now();
                if ($this->slots->overlapsBooking($booking, $type, $now) || $this->sessionIsGoneOrFull($booking, $now)) {
                    throw ValidationException::withMessages(['start' => __('statamic-booking::native.slot_taken')]);
                }
            }

            $this->clearProposals($booking);
            if ($confirm) {
                $this->confirmRequest($booking, $type);
            } else {
                $this->markRefundDue($booking);
                $this->storeCancelReason($booking, $reason);
                $this->close($booking, Booking::STATUS_REJECTED, CarbonImmutable::now());
                BookingCancelled::dispatch($booking, [], expired: $expiredAt !== null);
                $this->notifyCancellation($booking, $type);
                ExternalCalendars::booking($booking);
            }

            return true;
        });
    }

    private function confirmRequest(Booking $booking, EventType $type): string
    {
        $token = Str::random(40);
        $booking->update(['status' => Booking::STATUS_BOOKED, 'token_hash' => hash('sha256', $token)]);
        BookingMade::dispatch($booking, []);
        $this->notify($booking, $type, $token);
        ExternalCalendars::booking($booking);

        return $token;
    }

    private function clearProposals(Booking $booking): void
    {
        if (isset($booking->meta['proposals'])) {
            $booking->meta = array_diff_key($booking->meta, array_flip(['proposals', 'proposals_expire_at', 'proposal_host_ids']));
        }
    }

    private function prepareAvailability(): void
    {
        Schedule::ensureLockRow();
        if (Feed::query()->where('active', true)->exists()) {
            $this->feeds->refreshStale(60);
        }
        ExternalCalendars::refreshStale(60);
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
    private function reserve(EventType $type, CarbonImmutable $start, array $guest, ?CarbonImmutable $now, bool $hold = false, ?string $language = null): array
    {
        $session = $this->reserveSlot($type, $start, $now, $guest['email'] ?? null);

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
            'host_id' => $type->resolveHost()->id,
            'session_id' => $session?->id,
            'scheduled_at' => $start->utc(),
            'duration_minutes' => $type->duration_minutes,
            'type_snapshot' => TypeSnapshot::capture($type, Language::forNew($type, $language)),
            // A video provider makes its own link after the commit (Native/Conference); only a fixed link is known now.
            'meeting_url' => $type->location_type === 'link' && ! in_array($type->conference_provider, Conference::API, true) ? $type->location_value : null,
            'status' => $type->requires_confirmation ? Booking::STATUS_REQUESTED : Booking::STATUS_BOOKED,
            'token_hash' => hash('sha256', $token),
        ]);

        $this->assignCollectiveHosts($booking, $type, $start, $now);

        return ['booking' => $booking, 'token' => $token];
    }

    private function reserveSlot(EventType $type, CarbonImmutable $start, ?CarbonImmutable $now, ?string $email, ?Booking $ignore = null): ?GroupSession
    {
        if (($type->isGroup() || $type->isCollective()) && $type->coaching_session_type_id !== null) {
            // A coaching credit is for one-to-one sessions. The event type form refuses the pair; this is the server's own refusal for one that got in anyway.
            throw new LogicException('a group event type cannot be bound to coaching');
        }

        if (! $this->slots->isFree($type, $start, $now, $ignore)) {
            throw new SlotTakenException;
        }

        return $type->isGroup() ? $this->claimSeat($type, $start, $now ?? CarbonImmutable::now(), $email) : null;
    }

    private function assignCollectiveHosts(Booking $booking, EventType $type, CarbonImmutable $start, ?CarbonImmutable $now): void
    {
        if ($type->isCollective()) {
            $ids = $type->hosts()->get()->filter(fn (Host $host) => $host->isRequired())->pluck('id')
                ->merge(collect($this->slots->freeOptionalHosts($type, $start, $now, $booking))->pluck('id'))
                ->push($booking->host_id)->unique()->sort()->values()->all();
            $booking->hosts()->sync($ids);
        }
    }

    /** A late payment for a group seat: the session was cancelled meanwhile, or its other guests fill it. */
    private function sessionIsGoneOrFull(Booking $booking, CarbonImmutable $now): bool
    {
        $session = $booking->session_id === null ? null : GroupSession::query()->find($booking->session_id);
        if ($session === null) {
            return false;
        }

        return $session->status !== GroupSession::STATUS_OPEN
            || $session->bookings()->occupying($now)->whereKeyNot($booking->getKey())->count() >= $session->capacity;
    }

    /**
     * The session of a group appointment, opened by its first guest, with one more seat taken from it. Runs under the
     * global booking lock, and the session row is locked on top, so the count below is the real one: two guests
     * cannot take the last seat. The unique index lets only one of two parallel first guests create the session.
     */
    private function claimSeat(EventType $type, CarbonImmutable $start, CarbonImmutable $now, ?string $email = null): GroupSession
    {
        $hostId = $type->resolveHost()->id;
        $capacity = max(0, (int) $type->capacity);

        $key = ['event_type_id' => $type->id, 'host_id' => $hostId, 'starts_at' => UtcDateTime::format($start->utc())];
        // Under the global lock nobody else creates it meanwhile; the unique index still catches a path around the lock.
        $session = GroupSession::query()->where($key)->first()
            ?? GroupSession::query()->createOrFirst($key, ['capacity' => $capacity, 'status' => GroupSession::STATUS_OPEN]);

        $query = GroupSession::query()->whereKey($session->id);
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->toBase()->update(['id' => DB::raw('id')]);
        }
        $session = $query->lockForUpdate()->firstOrFail();

        $taken = $session->seatsTaken($now);
        if ($taken === 0 && ($session->capacity !== $capacity || $session->status !== GroupSession::STATUS_OPEN)) {
            // Nobody sits in it (its guests cancelled, or the host cancelled it): it opens afresh with the type as it is today.
            $session->update(['capacity' => $capacity, 'status' => GroupSession::STATUS_OPEN]);
        }

        if ($session->status !== GroupSession::STATUS_OPEN || $taken >= $session->capacity) {
            throw new SlotTakenException;
        }

        // One seat for one person: the same address cannot fill several seats of the session (adding guests is a step of its own).
        if ($email !== null && $session->bookings()->occupying($now)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()) {
            throw ValidationException::withMessages(['email' => __('statamic-booking::native.group_already_booked')]);
        }

        return $session;
    }

    /**
     * The host cancels a whole group appointment: every guest is cancelled and told, the session closes.
     * A paid guest is marked for a refund like on any host cancellation.
     */
    public function cancelSession(GroupSession $session): int
    {
        Schedule::ensureLockRow();

        return DB::transaction(function () use ($session): int {
            Schedule::lockCurrent();
            $query = GroupSession::query()->whereKey($session->id);
            if (DB::connection()->getDriverName() === 'sqlite') {
                $query->toBase()->update(['id' => DB::raw('id')]);
            }
            $locked = $query->lockForUpdate()->firstOrFail();
            // Cancelled meanwhile by someone else (a double click): nothing is left to do, and nobody is told twice.
            if ($locked->status !== GroupSession::STATUS_OPEN) {
                return 0;
            }

            $locked->update(['status' => GroupSession::STATUS_CANCELLED]);

            $now = CarbonImmutable::now();
            $cancelled = 0;
            foreach ($locked->bookings()->occupying($now)->orderBy('id')->get() as $guest) {
                $booking = $this->lockBooking($guest);
                // A guest who cancelled in the meantime is already closed and told: not a second time.
                if ($booking->isCancelled() || ! in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED, Booking::STATUS_HELD], true)) {
                    continue;
                }

                $type = $booking->eventType ?? throw new LogicException('booking '.$booking->external_id.' of a session has no event type');
                $this->markRefundDue($booking);
                $this->close($booking, Booking::STATUS_CANCELLED, $now);
                BookingCancelled::dispatch($booking, []);
                $this->notifyCancellation($booking, $type, tellGuestAboutRefund: true);
                ExternalCalendars::booking($booking);
                $cancelled++;
            }

            return $cancelled;
        });
    }

    /** The optional reason of a cancellation: plain text, at most 500 characters, escaped wherever it is shown. */
    private function storeCancelReason(Booking $booking, ?string $reason): void
    {
        $reason = $this->cleanReason($reason);
        if ($reason !== '') {
            $booking->meta = array_replace($booking->meta ?? [], ['cancel_reason' => $reason]);
        }
    }

    private function cleanReason(?string $reason): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $reason)), 0, 500);
    }

    private function markRefundDue(Booking $booking): void
    {
        if (isset($booking->meta['payment_id']) && ! ($booking->meta['refunded'] ?? false)) {
            $booking->meta = array_replace($booking->meta, ['refund_due' => true]);
        }
    }

    private function close(Booking $booking, string $status, CarbonImmutable $now): void
    {
        $this->clearProposals($booking);
        $booking->update([
            'status' => $status,
            'cancelled_at' => $now->utc(),
        ]);
    }

    private function notify(Booking $booking, EventType $type, ?string $token): void
    {
        $this->afterCommitForBrand($booking, function () use ($booking, $type, $token): void {
            // One try, at most five seconds, so the link is in this very mail. It never throws; without a link the
            // mails go out as they are and a follow-up mail brings the link once the queue has it.
            ImmediateAttempt::run($booking);

            $hosts = $this->hostEmails($booking, $type);
            $host = $hosts[0] ?? null;
            $manageUrl = $token === null ? null : $this->manageUrl($token);

            if ($booking->email !== null) {
                $this->queueMail($booking, $booking->email, new BookingConfirmationMail($booking, $type, $host, $manageUrl));
            }

            foreach ($hosts as $recipient) {
                $this->queueMail($booking, $recipient, new HostNotificationMail($booking, $type));
            }
        });
    }

    private function notifyCancellation(Booking $booking, EventType $type, bool $tellGuestAboutRefund = false): void
    {
        $this->afterCommitForBrand($booking, function () use ($booking, $type, $tellGuestAboutRefund): void {
            $hosts = $this->hostEmails($booking, $type);
            $host = $hosts[0] ?? null;
            if ($booking->email !== null) {
                $this->queueMail($booking, $booking->email, new BookingCancelledMail(
                    $booking, $type, $host,
                    guestRefundDue: ($tellGuestAboutRefund || $booking->status === Booking::STATUS_REJECTED) && (bool) ($booking->meta['refund_due'] ?? false),
                ));
            }

            foreach ($hosts as $recipient) {
                $this->queueMail($booking, $recipient, new BookingCancelledMail($booking, $type, $host, (bool) ($booking->meta['refund_due'] ?? false), forHost: true));
            }
        });
    }

    /**
     * The booking is committed by the time a mail goes out. A mail or queue
     * failure (with the sync queue that is an SMTP error) must not turn into a
     * 500 for a guest whose booking stands, and one failed mail must not keep
     * the next one from going out.
     */
    private function queueMail(Booking $booking, string $recipient, BookingMail $mail): void
    {
        try {
            app(BookingMailer::class)->queue($booking, $recipient, $mail);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function afterCommitForBrand(Booking $booking, \Closure $callback): void
    {
        DB::afterCommit(function () use ($booking, $callback): void {
            try {
                $brandId = $booking->meta['brand_id'] ?? null;
                if (is_int($brandId) && BrandContext::multiBrandEnabled()) {
                    BrandContext::runFor($brandId, $callback);

                    return;
                }

                $callback();
            } catch (Throwable $e) {
                report($e);
            }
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

    /**
     * Who is told about the booking: every host who sits in it (all participants of a collective booking), each at
     * their own address. The default host keeps using `native.host_email` as before; another host uses their own
     * address and falls back to it. The organiser comes first.
     *
     * @return list<string>
     */
    private function hostEmails(Booking $booking, EventType $type): array
    {
        $hosts = $booking->hosts()->get();
        if ($hosts->isEmpty() && $booking->host_id !== null) {
            $hosts = Host::query()->whereKey($booking->host_id)->get();
        }

        $defaultId = Host::default()->id;
        $emails = [];
        foreach ($hosts->sortBy(fn (Host $host) => $host->id === $booking->host_id ? 0 : 1) as $host) {
            $email = $host->notificationEmail($defaultId);
            if ($email !== null) {
                $emails[mb_strtolower($email)] = $email;
            }
        }

        if ($emails === []) {
            $fallback = $this->hostEmail($booking, $type);

            return $fallback === null ? [] : [$fallback];
        }

        return array_values($emails);
    }

    private function hostEmail(Booking $booking, EventType $type): ?string
    {
        $email = trim((string) config('statamic-booking.native.host_email'));
        if ($email !== '') {
            return $email;
        }

        // A request the host never hears about is a request nobody answers, so
        // it is logged every time. Without that duty it stays a once-per-process note.
        if ($booking->snapshot($type)?->requires_confirmation) {
            Log::error('statamic-booking: native.host_email is empty, the host was not told about a booking that needs confirmation.', [
                'booking_external_id' => $booking->external_id,
            ]);
        } else {
            once(fn () => Log::warning('statamic-booking: native.host_email is empty.'));
        }

        return null;
    }
}

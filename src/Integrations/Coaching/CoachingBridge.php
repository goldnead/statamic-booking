<?php

namespace Goldnead\StatamicBooking\Integrations\Coaching;

use Carbon\CarbonImmutable;
use Closure;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\Coaching\Contracts\Actor;
use Goldnead\Coaching\Contracts\Commands\CancelSession;
use Goldnead\Coaching\Contracts\Commands\RescheduleSession;
use Goldnead\Coaching\Contracts\Commands\ScheduleSession;
use Goldnead\Coaching\Contracts\SessionCommands;
use Goldnead\Coaching\Contracts\SessionResult;
use Goldnead\Coaching\Credits\PackageCreditService;
use Goldnead\Coaching\Models\CoachingPackagePurchase;
use Goldnead\Coaching\Models\CoachingSession;
use Goldnead\Coaching\Models\CoachingSessionType;
use Goldnead\Coaching\Models\CoachingStudent;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\CoachingCreditCheckFailedException;
use Goldnead\StatamicBooking\Native\NoCoachingCreditException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\User;
use Throwable;

class CoachingBridge
{
    private const SOURCE = 'statamic-booking';

    public static function register(): void
    {
        if (interface_exists(SessionCommands::class)) {
            Event::listen([BookingMade::class, BookingCancelled::class, BookingRescheduled::class], self::sync(...));
        }
    }

    public static function enabled(EventType $type): bool
    {
        return interface_exists(SessionCommands::class)
            && in_array($type->coaching_mode, [EventType::COACHING_TRACK, EventType::COACHING_CREDIT], true);
    }

    public static function noticeHours(EventType $type, ?Booking $booking = null): ?int
    {
        return (self::enabled($type) || isset($booking->meta['coaching']['session_external_id']))
            ? max(0, (int) config('coaching.min_cancellation_notice_hours', 24))
            : null;
    }

    public static function requireCredit(EventType $type, string $email): void
    {
        if (! self::enabled($type) || $type->coaching_mode !== EventType::COACHING_CREDIT) {
            return;
        }

        try {
            $student = self::student($email);
            if ($student !== null && self::purchase($student, $type) !== null) {
                return;
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not check coaching credit.', ['exception' => $e]);

            throw new CoachingCreditCheckFailedException(previous: $e);
        }

        throw new NoCoachingCreditException;
    }

    private static function student(string $email): ?CoachingStudent
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        $students = CoachingStudent::query()->where('brand_id', BrandContext::currentId());
        $student = (clone $students)->whereRaw('lower(trim(email)) = ?', [$email])->orderBy('id')->first();
        if ($student !== null) {
            return $student;
        }

        $user = User::findByEmail($email);

        return $user === null ? null : $students->where('user_id', $user->getAuthIdentifier())->orderBy('id')->first();
    }

    private static function purchase(CoachingStudent $student, EventType $type): ?CoachingPackagePurchase
    {
        $typeId = $type->coaching_session_type_id;
        if ($typeId !== null && ! CoachingSessionType::query()->where('brand_id', $student->brand_id)->whereKey($typeId)->exists()) {
            return null;
        }

        $credits = app(PackageCreditService::class);

        return $student->purchases()->where('brand_id', $student->brand_id)
            ->where('status', CoachingPackagePurchase::STATUS_ACTIVE)->whereNull('ended_at')
            ->where(fn ($query) => $query->where('expires_at', '>', now())->orWhereNull('expires_at'))
            ->with('packageTemplate')
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')->orderBy('purchased_at')->orderBy('id')
            ->lazy()->first(function (CoachingPackagePurchase $purchase) use ($typeId, $credits): bool {
                $packageTypeId = $purchase->packageTemplate?->session_type_id;
                if ($typeId !== null && $packageTypeId !== null && $typeId !== $packageTypeId) {
                    return false;
                }

                if ($purchase->isSubscription()) {
                    return $purchase->subscription_status === 'active'
                        && ($purchase->credits_balance > 0 || $purchase->rollover_balance > 0);
                }

                return ($credits->available($purchase) ?? 1) > 0;
            });
    }

    private static function sync(BookingMade|BookingCancelled|BookingRescheduled $event): void
    {
        $booking = $event->booking;
        if (! $booking->isNative() && ! (str_starts_with($booking->endpoint, 'native:') && isset($booking->meta['coaching']['session_external_id']))) {
            return;
        }

        $brandId = $booking->meta['brand_id'] ?? null;
        $run = function () use ($booking, $event): void {
            $query = Booking::query()->whereKey($booking->getKey());
            if (DB::connection()->getDriverName() === 'sqlite') {
                $query->toBase()->update(['id' => DB::raw('id')]);
            }

            $booking->setRawAttributes($query->lockForUpdate()->firstOrFail()->getAttributes(), true);
            $booking->unsetRelation('eventType');
            $previous = $booking->meta['coaching'] ?? [];
            $sessionId = $previous['session_external_id'] ?? null;

            if ($event instanceof BookingCancelled) {
                if ($sessionId === null) {
                    return;
                }

                $result = app(SessionCommands::class)->cancel(new CancelSession(
                    source: self::SOURCE,
                    externalId: $sessionId,
                    actor: $event->byGuest ? Actor::Student : Actor::Coach,
                    eventId: 'cancel:'.$booking->external_id,
                    occurredAt: $booking->cancelled_at,
                ));

                self::recordResult($booking, $result, $sessionId);

                return;
            }

            $scheduledAt = $booking->scheduled_at;
            if ($booking->isCancelled() || $scheduledAt === null) {
                return;
            }

            if ($event instanceof BookingRescheduled && $sessionId !== null) {
                self::move($booking, $sessionId, $scheduledAt);

                return;
            }

            $type = $booking->eventType;
            if ($booking->status === Booking::STATUS_BOOKED && $sessionId === null && $type !== null && self::enabled($type)) {
                if (($booking->meta['conflict'] ?? null) === 'past') {
                    self::record($booking, 'skipped_past');

                    return;
                }

                self::schedule($booking, $type, $scheduledAt);
            }
        };

        try {
            self::inBrand($brandId, fn () => DB::transaction($run));
        } catch (Throwable $e) {
            Log::warning('statamic-booking: coaching synchronization failed.', [
                'booking_external_id' => $booking->external_id,
                'exception' => $e,
            ]);

            try {
                self::inBrand($brandId, function () use ($booking): void {
                    $booking->refresh();
                    self::record($booking, 'error', 'exception', $booking->meta['coaching']['session_external_id'] ?? null);
                });
            } catch (Throwable $writeError) {
                Log::warning('statamic-booking: could not save coaching synchronization status.', ['exception' => $writeError]);
            }
        }
    }

    private static function inBrand(mixed $brandId, Closure $run): void
    {
        if (is_int($brandId) && BrandContext::multiBrandEnabled()) {
            BrandContext::runFor($brandId, $run);

            return;
        }

        $run();
    }

    private static function schedule(Booking $booking, EventType $type, CarbonImmutable $scheduledAt): void
    {
        $credit = $type->coaching_mode === EventType::COACHING_CREDIT;
        $student = self::student($booking->email ?? '');
        if ($student === null) {
            self::record($booking, $credit ? 'rejected' : 'no_student', $credit ? 'student_not_found' : null);

            return;
        }

        $purchase = $credit ? self::purchase($student, $type) : null;
        if ($credit && $purchase === null) {
            self::record($booking, 'rejected', 'no_credit');

            return;
        }

        $result = app(SessionCommands::class)->schedule(new ScheduleSession(
            source: self::SOURCE,
            externalId: $booking->external_id,
            studentId: $student->id,
            scheduledAt: $scheduledAt,
            packagePurchaseId: $purchase?->id,
            sessionTypeId: $type->coaching_session_type_id,
            title: $type->title,
            durationMinutes: $booking->duration_minutes,
            meetingUrl: $booking->meeting_url,
            eventId: 'schedule:'.$booking->external_id,
        ));

        self::recordResult($booking, $result, $result->ok() ? $booking->external_id : null);
    }

    private static function move(Booking $booking, string $sessionId, CarbonImmutable $scheduledAt): void
    {
        $commands = app(SessionCommands::class);
        $result = $commands->reschedule(new RescheduleSession(
            source: self::SOURCE,
            externalId: $sessionId,
            scheduledAt: $scheduledAt,
            newExternalId: $booking->external_id,
            eventId: 'reschedule:'.$booking->external_id,
        ));

        if ($result->reason === 'session_not_found') {
            // A retry can arrive after Coaching has already transferred the identity.
            $result = $commands->reschedule(new RescheduleSession(
                source: self::SOURCE,
                externalId: $booking->external_id,
                scheduledAt: $scheduledAt,
                eventId: 'reschedule:'.$booking->external_id,
            ));
        }

        self::recordResult($booking, $result, $result->ok() ? $booking->external_id : $sessionId);
    }

    private static function recordResult(Booking $booking, SessionResult $result, ?string $sessionId): void
    {
        $creditEffect = $result->creditEffect;
        if ($result->outcome->value === 'replayed' && $creditEffect === 'none') {
            $creditEffect = $booking->meta['coaching']['credit_effect'] ?? 'none';
        }

        self::record($booking, $result->outcome->value, $result->reason, $sessionId, $creditEffect, $result->session?->credit_state === CoachingSession::CREDIT_RESERVED);
    }

    private static function record(Booking $booking, string $outcome, ?string $reason = null, ?string $sessionId = null, string $creditEffect = 'none', bool $hasReservedCredit = false): void
    {
        if ($outcome === 'rejected') {
            Log::warning('statamic-booking: coaching refused synchronization.', [
                'booking_external_id' => $booking->external_id,
                'reason' => $reason,
            ]);
        }

        $coaching = ['outcome' => $outcome];
        if ($reason !== null) {
            $coaching['reason'] = $reason;
        }
        if ($sessionId !== null) {
            $coaching['session_external_id'] = $sessionId;
        }

        if ($hasReservedCredit) {
            $coaching['has_reserved_credit'] = true;
        }
        if (in_array($creditEffect, ['released', 'consumed'], true)) {
            $coaching['credit_effect'] = $creditEffect;
        }

        $booking->update(['meta' => array_replace($booking->meta ?? [], ['coaching' => $coaching])]);
    }
}

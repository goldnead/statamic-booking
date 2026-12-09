<?php

// The contract declarations mirror the optional coaching addon.

namespace Goldnead\Coaching\Contracts {
    use Goldnead\Coaching\Contracts\Commands\CancelSession;
    use Goldnead\Coaching\Contracts\Commands\CompleteSession;
    use Goldnead\Coaching\Contracts\Commands\MarkNoShow;
    use Goldnead\Coaching\Contracts\Commands\RescheduleSession;
    use Goldnead\Coaching\Contracts\Commands\ScheduleSession;
    use Goldnead\Coaching\Models\CoachingSession;

    /**
     * Who caused a status change. It decides what a cancellation does to the credit:
     * a student cancelling late loses the unit, the coach and the system never
     * cost the student one.
     */
    enum Actor: string
    {
        case Student = 'student';
        case Coach = 'coach';
        case System = 'system';
    }

    enum Outcome: string
    {
        /** The command changed something. */
        case Applied = 'applied';

        /** The same command (or one that leads to the state already reached) arrived again. Nothing changed. */
        case Replayed = 'replayed';

        /** The command was refused. {@see SessionResult::$reason} says why; nothing changed. */
        case Rejected = 'rejected';
    }

    /**
     * The seam for foreign session sources.
     *
     * A source is whatever books and runs sessions: a calendar, a video tool, the
     * coach typing them in. It translates its own events into these five commands
     * and hands them over; the core knows nothing else about it. Resolve this
     * interface from the container.
     *
     * Every command runs inside the current brand (run adapters in
     * `BrandContext::runFor($brand, …)`), takes a row lock on the session and is
     * idempotent: a replayed or parallel delivery never changes the credit twice.
     * A refused command returns a {@see SessionResult} with a reason; it does not
     * throw.
     */
    interface SessionCommands
    {
        public function schedule(ScheduleSession $command): SessionResult;

        public function reschedule(RescheduleSession $command): SessionResult;

        public function cancel(CancelSession $command): SessionResult;

        public function markNoShow(MarkNoShow $command): SessionResult;

        public function complete(CompleteSession $command): SessionResult;
    }

    /**
     * What a session command did. A refused command is a result, not an exception:
     * a source delivering events must be able to log the reason and move on.
     *
     * Reasons: `invalid_identity`, `student_not_found`, `purchase_not_found`,
     * `purchase_mismatch`, `purchase_ended`, `session_type_not_found`,
     * `type_mismatch`, `no_credit`, `ownership_mismatch`, `session_not_found`,
     * `invalid_transition`.
     */
    final class SessionResult
    {
        /**
         * @param  list<string>  $warnings  non-blocking business rule violations
         */
        public function __construct(
            public readonly Outcome $outcome,
            public readonly ?CoachingSession $session = null,
            public readonly ?string $reason = null,
            public readonly string $creditEffect = 'none',
            public readonly array $warnings = [],
        ) {}

        /** @param  list<string>  $warnings */
        public static function applied(CoachingSession $session, string $creditEffect = 'none', array $warnings = []): self
        {
            return new self(Outcome::Applied, $session, null, $creditEffect, $warnings);
        }

        public static function replayed(CoachingSession $session): self
        {
            return new self(Outcome::Replayed, $session);
        }

        public static function rejected(string $reason, ?CoachingSession $session = null): self
        {
            return new self(Outcome::Rejected, $session, $reason);
        }

        public function wasApplied(): bool
        {
            return $this->outcome === Outcome::Applied;
        }

        /** Applied or replayed: the session is in the state the command asked for. */
        public function ok(): bool
        {
            return $this->outcome !== Outcome::Rejected;
        }
    }
}

namespace Goldnead\Coaching\Contracts\Commands {
    use Carbon\CarbonInterface;
    use Goldnead\Coaching\Contracts\Actor;

    /**
     * What every command from a session source carries.
     *
     * The source is an opaque name chosen by whoever writes the adapter; the core
     * does not know any calendar, video or practice-management system. Together
     * with the external id it is the session's identity (unique per brand).
     *
     * `eventId` is the source's own id for this delivery. When it is set, delivering
     * the same event again does nothing. Without it, idempotency still holds
     * through the state machine: a cancel for a cancelled session is a replay.
     *
     * `occurredAt` is when the thing happened at the source, not when it arrived.
     * The cancellation notice is measured against it, so a late-delivered event
     * is judged by when the student really cancelled. Defaults to now.
     */
    abstract class SessionCommand
    {
        /**
         * @param  array<string, mixed>  $meta  kept on the transition as received; never interpreted
         */
        public function __construct(
            public readonly string $source,
            public readonly string $externalId,
            public readonly ?string $eventId = null,
            public readonly ?CarbonInterface $occurredAt = null,
            public readonly array $meta = [],
        ) {}
    }

    /**
     * Cancel a scheduled session.
     *
     * - Student, `min_cancellation_notice_hours` or more before the session
     *   (exactly at the limit counts as in time): the unit is released.
     * - Student, later: the unit is used.
     * - Coach or system, any time: the unit is released.
     */
    final class CancelSession extends SessionCommand
    {
        /**
         * @param  array<string, mixed>  $meta
         */
        public function __construct(
            string $source,
            string $externalId,
            public readonly Actor $actor,
            ?string $eventId = null,
            ?CarbonInterface $occurredAt = null,
            array $meta = [],
        ) {
            parent::__construct($source, $externalId, $eventId, $occurredAt, $meta);
        }
    }

    /** The session took place. The unit is used. */
    final class CompleteSession extends SessionCommand
    {
        /**
         * @param  array<string, mixed>  $meta
         */
        public function __construct(
            string $source,
            string $externalId,
            public readonly ?string $summary = null,
            ?string $eventId = null,
            ?CarbonInterface $occurredAt = null,
            array $meta = [],
        ) {
            parent::__construct($source, $externalId, $eventId, $occurredAt, $meta);
        }
    }

    /** The student did not come. The unit is used. */
    final class MarkNoShow extends SessionCommand {}

    /**
     * Move a scheduled session. The reserved unit stays reserved; moving it is not
     * a cancellation. `newExternalId` is for sources whose id changes when a booking
     * moves; the session keeps its identity until then.
     */
    final class RescheduleSession extends SessionCommand
    {
        /**
         * @param  array<string, mixed>  $meta
         */
        public function __construct(
            string $source,
            string $externalId,
            public readonly CarbonInterface $scheduledAt,
            public readonly ?string $newExternalId = null,
            ?string $eventId = null,
            ?CarbonInterface $occurredAt = null,
            array $meta = [],
        ) {
            parent::__construct($source, $externalId, $eventId, $occurredAt, $meta);
        }
    }

    /**
     * Create a session, or update the one this identity already names.
     *
     * The source names the student and, if the session spends package credit, the
     * purchase and the session type. All of them are checked against the current
     * brand and against each other before anything is written; a source cannot
     * borrow somebody else's student, package or type. An update never changes
     * whom the session belongs to.
     *
     * With a purchase, one unit is reserved. If none is left the command is refused
     * (`no_credit`) and no session is created.
     */
    final class ScheduleSession extends SessionCommand
    {
        /**
         * @param  array<string, mixed>  $meta
         */
        public function __construct(
            string $source,
            string $externalId,
            public readonly int $studentId,
            public readonly CarbonInterface $scheduledAt,
            public readonly ?int $packagePurchaseId = null,
            public readonly ?int $sessionTypeId = null,
            public readonly ?string $title = null,
            public readonly ?int $durationMinutes = null,
            public readonly ?string $meetingUrl = null,
            ?string $eventId = null,
            ?CarbonInterface $occurredAt = null,
            array $meta = [],
        ) {
            parent::__construct($source, $externalId, $eventId, $occurredAt, $meta);
        }
    }
}

namespace Goldnead\Coaching\Models {
    use Goldnead\BrandContext\Concerns\HasBrand;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\BelongsTo;
    use Illuminate\Database\Eloquent\Relations\HasMany;
    use Statamic\Contracts\Auth\User as UserContract;
    use Statamic\Facades\User;

    /**
     * @property int $id
     * @property int $brand_id
     * @property string|null $email
     * @property string|null $user_id
     */
    class CoachingStudent extends Model
    {
        use HasBrand;

        public function user(): ?UserContract
        {
            return $this->user_id === null ? null : User::find($this->user_id);
        }

        /** @return HasMany<CoachingPackagePurchase, $this> */
        public function purchases(): HasMany
        {
            return $this->hasMany(CoachingPackagePurchase::class, 'student_id');
        }
    }

    class CoachingSessionType extends Model
    {
        use HasBrand;

        protected function casts(): array
        {
            return [
                'duration_minutes' => 'integer',
                'is_active' => 'boolean',
                'sort_order' => 'integer',
            ];
        }
    }

    /** @property int|null $session_type_id */
    class CoachingPackageTemplate extends Model
    {
        use HasBrand;

        public const TYPE_SUBSCRIPTION = 'subscription';

        protected function casts(): array
        {
            return [
                'total_sessions' => 'integer',
                'monthly_credits' => 'integer',
                'allow_rollover' => 'boolean',
                'max_rollover_credits' => 'integer',
                'is_active' => 'boolean',
                'validity_period_months' => 'integer',
                'booking_window_days' => 'integer',
                'max_scheduling_window_days' => 'integer',
            ];
        }

        public function isSubscription(): bool
        {
            return $this->package_type === self::TYPE_SUBSCRIPTION;
        }
    }

    /**
     * @property int $id
     * @property string|null $subscription_status
     * @property int $credits_balance
     * @property int $rollover_balance
     * @property int $total_sessions
     * @property int $reserved_sessions
     * @property int $used_sessions
     * @property bool $is_unlimited
     */
    class CoachingPackagePurchase extends Model
    {
        public const STATUS_ACTIVE = 'active';

        use HasBrand;

        protected function casts(): array
        {
            return [
                'is_unlimited' => 'boolean',
                'total_sessions' => 'integer',
                'used_sessions' => 'integer',
                'reserved_sessions' => 'integer',
                'credits_balance' => 'integer',
                'rollover_balance' => 'integer',
                'ended_sessions' => 'integer',
                'last_refresh_at' => 'datetime',
                'next_refresh_at' => 'datetime',
                'purchased_at' => 'datetime',
                'expires_at' => 'datetime',
                'ended_at' => 'datetime',
            ];
        }

        public function isExpired(): bool
        {
            return $this->expires_at !== null && $this->expires_at->isPast();
        }

        /** @return BelongsTo<CoachingPackageTemplate, $this> */
        public function packageTemplate(): BelongsTo
        {
            return $this->belongsTo(CoachingPackageTemplate::class, 'package_template_id');
        }

        public function isSubscription(): bool
        {
            if ($this->packageTemplate !== null) {
                return $this->packageTemplate->isSubscription();
            }

            return $this->subscription_status !== null;
        }
    }
    /** @property string $credit_state */
    class CoachingSession extends Model
    {
        use HasBrand;

        public const STATUS_SCHEDULED = 'scheduled';

        public const STATUS_COMPLETED = 'completed';

        public const STATUS_CANCELLED = 'cancelled';

        public const STATUS_NO_SHOW = 'no-show';

        public const CREDIT_NONE = 'none';

        public const CREDIT_RESERVED = 'reserved';

        public const CREDIT_CONSUMED = 'consumed';

        public const CREDIT_RELEASED = 'released';

        protected function casts(): array
        {
            return [
                'scheduled_at' => 'datetime',
                'completed_at' => 'datetime',
                'published_at' => 'datetime',
                'cancelled_at' => 'datetime',
                'duration_minutes' => 'integer',
                'media' => 'array',
            ];
        }
    }
}

namespace Goldnead\Coaching\Credits {
    use Goldnead\Coaching\Models\CoachingPackagePurchase;

    class PackageCreditService
    {
        public function available(CoachingPackagePurchase $purchase): ?int
        {
            if ($purchase->is_unlimited) {
                return null;
            }

            if ($purchase->status !== CoachingPackagePurchase::STATUS_ACTIVE || $purchase->ended_at !== null) {
                return 0;
            }

            if ($purchase->isExpired()) {
                return 0;
            }

            if ($purchase->isSubscription()) {
                return $purchase->subscription_status === 'active'
                    ? $purchase->credits_balance + $purchase->rollover_balance
                    : 0;
            }

            return max(0, $purchase->total_sessions - $purchase->used_sessions - $purchase->reserved_sessions);
        }
    }
}

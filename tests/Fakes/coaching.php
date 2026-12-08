<?php

namespace Goldnead\Coaching\Contracts {
    use Goldnead\Coaching\Contracts\Commands\CancelSession;
    use Goldnead\Coaching\Contracts\Commands\RescheduleSession;
    use Goldnead\Coaching\Contracts\Commands\ScheduleSession;

    interface SessionCommands
    {
        public function schedule(ScheduleSession $command): SessionResult;

        public function reschedule(RescheduleSession $command): SessionResult;

        public function cancel(CancelSession $command): SessionResult;
    }

    enum Actor: string
    {
        case Student = 'student';
        case Coach = 'coach';
    }

    enum Outcome: string
    {
        case Applied = 'applied';
        case Replayed = 'replayed';
        case Rejected = 'rejected';
    }

    final class SessionResult
    {
        public function __construct(public readonly Outcome $outcome, public readonly ?string $reason = null) {}

        public function ok(): bool
        {
            return $this->outcome !== Outcome::Rejected;
        }
    }
}

namespace Goldnead\Coaching\Contracts\Commands {
    use Carbon\CarbonInterface;
    use Goldnead\Coaching\Contracts\Actor;

    final class ScheduleSession
    {
        public function __construct(
            public readonly string $source,
            public readonly string $externalId,
            public readonly int $studentId,
            public readonly CarbonInterface $scheduledAt,
            public readonly ?int $packagePurchaseId = null,
            public readonly ?int $sessionTypeId = null,
            public readonly ?string $title = null,
            public readonly ?int $durationMinutes = null,
            public readonly ?string $meetingUrl = null,
            public readonly ?string $eventId = null,
        ) {}
    }

    final class CancelSession
    {
        public function __construct(
            public readonly string $source,
            public readonly string $externalId,
            public readonly Actor $actor,
            public readonly ?CarbonInterface $occurredAt = null,
        ) {}
    }

    final class RescheduleSession
    {
        public function __construct(
            public readonly string $source,
            public readonly string $externalId,
            public readonly CarbonInterface $scheduledAt,
            public readonly ?string $newExternalId = null,
            public readonly ?string $eventId = null,
        ) {}
    }
}

namespace Goldnead\Coaching\Models {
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
        protected $guarded = [];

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
        protected $guarded = [];
    }

    /** @property int|null $session_type_id */
    class CoachingPackageTemplate extends Model
    {
        protected $guarded = [];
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

        protected $guarded = [];

        /** @return BelongsTo<CoachingPackageTemplate, $this> */
        public function packageTemplate(): BelongsTo
        {
            return $this->belongsTo(CoachingPackageTemplate::class);
        }

        public function isSubscription(): bool
        {
            return $this->packageTemplate?->package_type === 'subscription';
        }
    }
}

namespace Goldnead\Coaching\Credits {
    use Goldnead\Coaching\Models\CoachingPackagePurchase;

    class PackageCreditService
    {
        public function available(CoachingPackagePurchase $purchase): ?int
        {
            return $purchase->is_unlimited ? null : max(0, $purchase->total_sessions - $purchase->used_sessions - $purchase->reserved_sessions);
        }
    }
}

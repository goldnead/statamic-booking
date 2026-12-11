<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * One booking, as the provider reported it.
 *
 * @property string $endpoint
 * @property string $external_id
 * @property string $status
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $hold_expires_at
 * @property CarbonImmutable|null $reminder_sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $id
 * @property string|null $token_hash
 * @property-read EventType|null $eventType
 * @property int|null $event_type_id
 * @property int|null $host_id
 * @property int|null $session_id Set for a guest of a group appointment, null for a single appointment.
 * @property string|null $timezone
 * @property int|null $duration_minutes
 * @property string|null $name
 * @property string|null $email
 * @property string|null $meeting_url
 * @property array<string, mixed>|null $meta
 * @property array<string, mixed>|null $type_snapshot
 */
class Booking extends Model
{
    use BelongsToHost;

    public const STATUS_BOOKED = 'booked';

    public const STATUS_RESCHEDULED = 'rescheduled';

    public const STATUS_CANCELLED = 'cancelled';

    /** Declined by the organiser. A different fact from "the visitor cancelled". */
    public const STATUS_REJECTED = 'rejected';

    /** Asked for, not yet agreed. Deliberately not "upcoming". */
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_HELD = 'held';

    public const STATUS_EXPIRED = 'expired';

    public const HOLD_RELEASE_REASONS = [
        'payment_failed',
        'checkout_abandoned',
        'hold_expired',
        'checkout_refused',
        'checkout_failed',
    ];

    protected $guarded = [];

    /**
     * The table, from `statamic-booking.table`.
     *
     * A site that already has a `bookings` table of its own is the normal case
     * rather than an exotic one; without a choice the migration fails on
     * install. Read on every call so the model, the migration, the CP guard
     * and the insights metrics cannot disagree.
     */
    public static function tableName(): string
    {
        $table = config('statamic-booking.table');

        return is_string($table) && $table !== '' ? $table : 'bookings';
    }

    public function getTable(): string
    {
        return static::tableName();
    }

    /**
     * Every status this package writes.
     *
     * One list, so the filter, the screen and the model cannot drift apart.
     *
     * @return list<string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_BOOKED,
            self::STATUS_RESCHEDULED,
            self::STATUS_REQUESTED,
            self::STATUS_HELD,
            self::STATUS_EXPIRED,
            self::STATUS_CANCELLED,
            self::STATUS_REJECTED,
        ];
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => UtcDateTime::class,
            'cancelled_at' => UtcDateTime::class,
            'hold_expires_at' => UtcDateTime::class,
            'reminder_sent_at' => UtcDateTime::class,
            'event_type_id' => 'integer',
            'meta' => 'array',
            'type_snapshot' => 'array',
            'duration_minutes' => 'integer',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUpcoming(Builder $query): Builder
    {
        // Include only appointments that have been confirmed.
        return $query->whereNull('cancelled_at')
            ->whereNotIn('status', [self::STATUS_REQUESTED, self::STATUS_HELD, self::STATUS_EXPIRED])
            ->where('scheduled_at', '>=', UtcDateTime::format(now()))
            ->orderBy('scheduled_at');
    }

    /**
     * What takes the host's time (and a seat in a group): confirmed and requested bookings, and held ones until the hold runs out.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOccupying(Builder $query, CarbonInterface $now): Builder
    {
        return $query->where(function (Builder $query) use ($now): void {
            $query->whereIn('status', [self::STATUS_BOOKED, self::STATUS_RESCHEDULED])
                ->orWhere(fn (Builder $query) => $query->where('status', self::STATUS_REQUESTED)
                    ->where(fn (Builder $query) => $query->whereNull('meta->proposals')
                        ->orWhere('meta->proposals_expire_at', '<=', UtcDateTime::format($now))))
                ->orWhere(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_HELD)
                        ->where('hold_expires_at', '>', UtcDateTime::format($now));
                });
        });
    }

    /**
     * Everybody who sits in a collective booking (the organiser, `host_id`, included). Empty for single and group bookings.
     *
     * @return BelongsToMany<Host, $this>
     */
    public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(Host::class, static::tableName().'_booking_hosts', 'booking_id', 'host_id')->withTimestamps();
    }

    /** @return BelongsTo<GroupSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(GroupSession::class, 'session_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForEndpoint(Builder $query, string $endpoint): Builder
    {
        return $query->where('endpoint', $endpoint);
    }

    /** @return BelongsTo<EventType, $this> */
    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class);
    }

    public function snapshot(?EventType $fallback = null): ?EventType
    {
        return TypeSnapshot::type($this, $fallback);
    }

    public function snapshotLanguage(): ?string
    {
        $language = $this->type_snapshot['language'] ?? null;

        return is_string($language) ? $language : null;
    }

    public function isExpiredHold(): bool
    {
        return $this->status === self::STATUS_EXPIRED
            || ($this->status === self::STATUS_CANCELLED && in_array($this->meta['reason'] ?? null, self::HOLD_RELEASE_REASONS, true));
    }

    public function isNative(): bool
    {
        return $this->event_type_id !== null && str_starts_with($this->endpoint, 'native:');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }
}

<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The shared row of one group appointment (one event type, one host, one start). Guests are bookings that point
 * here by `session_id`; the database allows one session per type, host and start.
 *
 * @property int $id
 * @property int $event_type_id
 * @property int $host_id
 * @property CarbonImmutable $starts_at
 * @property int $capacity
 * @property string $status
 */
class GroupSession extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $attributes = ['status' => self::STATUS_OPEN];

    public function getTable(): string
    {
        return Booking::tableName().'_sessions';
    }

    protected function casts(): array
    {
        return [
            'starts_at' => UtcDateTime::class,
            'event_type_id' => 'integer',
            'host_id' => 'integer',
            'capacity' => 'integer',
        ];
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'session_id');
    }

    /** @return BelongsTo<EventType, $this> */
    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class, 'event_type_id');
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class, 'host_id');
    }

    /** Seats in use: confirmed and requested guests, and held ones whose hold has not run out. */
    public function seatsTaken(?CarbonInterface $now = null): int
    {
        return $this->bookings()->occupying($now ?? CarbonImmutable::now())->count();
    }

    /**
     * The seats in use of many sessions in one query, for a list: `[session id => seats]` (a session nobody sits in has 0).
     *
     * @param  iterable<int|string>  $ids
     * @return array<int, int>
     */
    public static function seatCounts(iterable $ids, ?CarbonInterface $now = null): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values();
        $counts = array_fill_keys($ids->all(), 0);
        if ($ids->isEmpty()) {
            return $counts;
        }

        $rows = Booking::query()->whereIn('session_id', $ids->all())->occupying($now ?? CarbonImmutable::now())
            ->selectRaw('session_id, count(*) as seats')->groupBy('session_id')->pluck('seats', 'session_id');
        foreach ($rows as $id => $seats) {
            $counts[(int) $id] = (int) $seats;
        }

        return $counts;
    }
}

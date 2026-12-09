<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $event_type_id
 * @property string $token
 * @property string|null $note
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $used_at
 * @property string|null $booking_external_id
 */
class SingleLink extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'token_hash'];

    public function getTable(): string
    {
        return Booking::tableName().'_single_links';
    }

    protected function casts(): array
    {
        return ['event_type_id' => 'integer', 'token' => 'encrypted', 'expires_at' => UtcDateTime::class, 'used_at' => UtcDateTime::class];
    }

    /** @return BelongsTo<EventType, $this> */
    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class);
    }

    public static function issue(int $eventTypeId, ?string $note = null, ?CarbonImmutable $expiresAt = null): self
    {
        $token = Str::random(40);

        return self::query()->create([
            'event_type_id' => $eventTypeId,
            'token_hash' => hash('sha256', $token),
            'token' => $token,
            'note' => $note,
            'expires_at' => $expiresAt,
        ]);
    }

    /** @return Builder<self> */
    public static function forToken(string $token): Builder
    {
        return self::query()->where('token_hash', hash('sha256', $token));
    }

    public function status(CarbonImmutable $now): string
    {
        return match (true) {
            $this->used_at !== null => 'used',
            $this->expires_at !== null && $this->expires_at <= $now => 'expired',
            default => 'open',
        };
    }
}

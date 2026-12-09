<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * The host's Google Calendar, connected through OAuth.
 *
 * One row per site. Both tokens are stored encrypted and are never serialised:
 * `$hidden` keeps them out of `toArray()` and out of any JSON a screen builds
 * from the model by accident.
 *
 * @property int $id
 * @property string $calendar_id
 * @property string|null $access_token
 * @property CarbonImmutable|null $access_expires_at
 * @property string|null $refresh_token
 * @property string|null $scope
 * @property string $status
 * @property bool $read_busy
 * @property bool $write_events
 * @property list<array{string, string}>|null $busy
 * @property CarbonImmutable|null $fetched_at
 * @property CarbonImmutable|null $attempted_at
 * @property string|null $last_error
 * @property string|null $write_error
 * @property CarbonImmutable|null $write_failed_at
 * @property CarbonImmutable|null $connected_at
 */
class GoogleConnection extends Model
{
    public const STATUS_CONNECTED = 'connected';

    /** The refresh token no longer works: the host has to connect again. */
    public const STATUS_REAUTH = 'reauth_required';

    protected $guarded = [];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $attributes = [
        'calendar_id' => 'primary',
        'status' => self::STATUS_CONNECTED,
        'read_busy' => true,
        'write_events' => true,
    ];

    public function getTable(): string
    {
        return Booking::tableName().'_google';
    }

    public static function current(): ?self
    {
        return static::query()->orderBy('id')->first();
    }

    /** Whether new and changed bookings are to be written to Google right now. */
    public static function writes(): bool
    {
        return static::query()->where('write_events', true)->where('status', self::STATUS_CONNECTED)->exists();
    }

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'read_busy' => 'boolean',
            'write_events' => 'boolean',
            'busy' => 'array',
            'access_expires_at' => UtcDateTime::class,
            'fetched_at' => UtcDateTime::class,
            'attempted_at' => UtcDateTime::class,
            'write_failed_at' => UtcDateTime::class,
            'connected_at' => UtcDateTime::class,
        ];
    }
}

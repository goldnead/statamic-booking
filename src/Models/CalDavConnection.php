<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Concerns\BelongsToHost;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/**
 * One CalDAV account of the host (iCloud with an app-specific password, Fastmail, Nextcloud, any server).
 * A site can hold several; each lists its calendars in {@see CalDavCalendarEntry}.
 *
 * The password is stored encrypted and never serialised: `$hidden` keeps it out of `toArray()` and out
 * of any JSON a screen builds from the model by accident.
 *
 * @property int $id
 * @property int|null $host_id
 * @property string|null $label
 * @property string $server_url
 * @property string $username
 * @property string|null $password
 * @property string|null $principal_url
 * @property string|null $home_url
 * @property string $status
 * @property string|null $last_error
 * @property string|null $write_error
 * @property CarbonImmutable|null $write_failed_at
 * @property CarbonImmutable|null $connected_at
 * @property CarbonImmutable|null $catch_up_since Set when the account is connected: the catch-up skips bookings made before until the host confirms.
 * @property CarbonImmutable|null $updated_at
 */
class CalDavConnection extends Model
{
    use BelongsToHost;

    public const STATUS_CONNECTED = 'connected';

    /** The server refused the login: the host has to enter the password again. */
    public const STATUS_REAUTH = 'reauth_required';

    protected $fillable = [
        'host_id', 'label', 'server_url', 'username', 'password', 'principal_url', 'home_url', 'status',
        'last_error', 'write_error', 'write_failed_at', 'connected_at',
    ];

    protected $hidden = ['password'];

    protected $attributes = ['status' => self::STATUS_CONNECTED];

    public function getTable(): string
    {
        return Booking::tableName().'_caldav';
    }

    /** @return HasMany<CalDavCalendarEntry, $this> */
    public function calendars(): HasMany
    {
        return $this->hasMany(CalDavCalendarEntry::class, 'caldav_id')->orderBy('summary')->orderBy('id');
    }

    /** @return Collection<int, CalDavConnection> */
    public static function accounts(): Collection
    {
        /** @var Collection<int, CalDavConnection> $accounts */
        $accounts = self::tablesExist() ? self::query()->orderBy('id')->get() : new Collection;

        return $accounts;
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    public function displayName(): string
    {
        return $this->label ?: $this->username.' ('.(string) parse_url($this->server_url, PHP_URL_HOST).')';
    }

    public static function tablesExist(): bool
    {
        return Schema::hasTable((new self)->getTable()) && Schema::hasTable((new CalDavCalendarEntry)->getTable());
    }

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'write_failed_at' => UtcDateTime::class,
            'connected_at' => UtcDateTime::class,
            'catch_up_since' => UtcDateTime::class,
        ];
    }
}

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
 * One Google account of the host, connected through OAuth. A site can hold several
 * (a business and a private one); each lists its calendars in {@see GoogleCalendarEntry}.
 *
 * Both tokens are stored encrypted and are never serialised: `$hidden` keeps them out of
 * `toArray()` and out of any JSON a screen builds from the model by accident.
 *
 * @property int $id
 * @property int|null $host_id
 * @property string|null $email
 * @property string|null $access_token
 * @property CarbonImmutable|null $access_expires_at
 * @property string|null $refresh_token
 * @property string|null $scope
 * @property string $status
 * @property string|null $last_error
 * @property string|null $write_error
 * @property CarbonImmutable|null $write_failed_at
 * @property CarbonImmutable|null $connected_at
 * @property CarbonImmutable|null $catch_up_since Set when the account is connected: the catch-up skips bookings made before until the host confirms.
 * @property CarbonImmutable|null $updated_at
 */
class GoogleConnection extends Model
{
    use BelongsToHost;

    public const STATUS_CONNECTED = 'connected';

    /** The refresh token no longer works: the host has to connect again. */
    public const STATUS_REAUTH = 'reauth_required';

    protected $fillable = [
        'host_id', 'email', 'access_token', 'refresh_token', 'access_expires_at', 'scope', 'status',
        'last_error', 'write_error', 'write_failed_at', 'connected_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $attributes = ['status' => self::STATUS_CONNECTED];

    public function getTable(): string
    {
        return Booking::tableName().'_google';
    }

    /** @return HasMany<GoogleCalendarEntry, $this> */
    public function calendars(): HasMany
    {
        return $this->hasMany(GoogleCalendarEntry::class, 'google_id')->orderByDesc('is_primary')->orderBy('summary')->orderBy('id');
    }

    /** @return Collection<int, GoogleConnection> */
    public static function accounts(): Collection
    {
        /** @var Collection<int, GoogleConnection> $accounts */
        $accounts = self::tablesExist() ? self::query()->orderBy('id')->get() : new Collection;

        return $accounts;
    }

    /** Which of the permissions Google granted at the last consent. */
    public function grants(string $scope): bool
    {
        return in_array($scope, preg_split('/\s+/', trim((string) $this->scope)) ?: [], true);
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    private static bool $tablesKnown = false;

    /**
     * Asked before every read that can run inside a booking transaction: a query on a missing table
     * (addon updated, `migrate` not run yet) would poison that transaction on PostgreSQL.
     */
    public static function tablesExist(): bool
    {
        return self::$tablesKnown = self::$tablesKnown
            || (Schema::hasTable((new self)->getTable()) && Schema::hasTable((new GoogleCalendarEntry)->getTable()));
    }

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_expires_at' => UtcDateTime::class,
            'write_failed_at' => UtcDateTime::class,
            'connected_at' => UtcDateTime::class,
            'catch_up_since' => UtcDateTime::class,
        ];
    }
}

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
 * One Microsoft account of the host, connected through OAuth. A site can hold several
 * (a business and a private one); each lists its calendars in {@see MicrosoftCalendarEntry}.
 *
 * Both tokens are stored encrypted and are never serialised: `$hidden` keeps them out of
 * `toArray()` and out of any JSON a screen builds from the model by accident.
 *
 * @property int $id
 * @property int|null $host_id
 * @property string $graph_user_id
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
class MicrosoftConnection extends Model
{
    use BelongsToHost;

    public const STATUS_CONNECTED = 'connected';

    /** The refresh token no longer works: the host has to connect again. */
    public const STATUS_REAUTH = 'reauth_required';

    protected $fillable = [
        'host_id', 'graph_user_id', 'email', 'access_token', 'refresh_token', 'access_expires_at', 'scope', 'status',
        'last_error', 'write_error', 'write_failed_at', 'connected_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected $attributes = ['status' => self::STATUS_CONNECTED];

    public function getTable(): string
    {
        return Booking::tableName().'_microsoft';
    }

    /** @return HasMany<MicrosoftCalendarEntry, $this> */
    public function calendars(): HasMany
    {
        return $this->hasMany(MicrosoftCalendarEntry::class, 'microsoft_id')->orderByDesc('is_primary')->orderBy('summary')->orderBy('id');
    }

    /** @return Collection<int, MicrosoftConnection> */
    public static function accounts(): Collection
    {
        /** @var Collection<int, MicrosoftConnection> $accounts */
        $accounts = self::tablesExist() ? self::query()->orderBy('id')->get() : new Collection;

        return $accounts;
    }

    public function canRead(): bool
    {
        return $this->canWrite() || $this->grants('Calendars.Read');
    }

    public function canWrite(): bool
    {
        return $this->grants('Calendars.ReadWrite');
    }

    private function grants(string $scope): bool
    {
        $scopes = preg_split('/\s+/', trim((string) $this->scope)) ?: [];

        return in_array($scope, $scopes, true) || in_array('https://graph.microsoft.com/'.$scope, $scopes, true);
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    public static function tablesExist(): bool
    {
        return Schema::hasTable((new self)->getTable()) && Schema::hasTable((new MicrosoftCalendarEntry)->getTable());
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

<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One person who takes appointments. Identity only (name, address, optional link to a Statamic user);
 * the weekly hours, the timezone and the subscription token stay on the host's {@see Schedule} row.
 *
 * `user_id` is the id of a Statamic user, for rights per host and for statamic-teams later. Nothing reads it yet:
 * wave 2 knows no rights per host (a user with `manage booking setup` sees every host).
 *
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string|null $user_id
 * @property bool $active
 * @property Pivot|null $pivot Set when the host comes through EventType::hosts().
 */
class Host extends Model
{
    protected $guarded = [];

    protected $attributes = ['active' => true];

    public function getTable(): string
    {
        return Booking::tableName().'_hosts';
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * The host every row without a `host_id` belongs to, and the one the single-host code paths mean:
     * the oldest. Created on first use for a site that never had one.
     */
    /** Whether this host must be free for a collective type (read off the pivot of EventType::hosts()). */
    public function isRequired(): bool
    {
        return (bool) $this->pivot?->getAttribute('required');
    }

    public static function default(): self
    {
        $host = static::query()->orderBy('id')->first();
        if ($host !== null) {
            return $host;
        }

        return static::query()->create([
            'name' => self::fallbackName(),
            'email' => self::configuredEmail(),
        ]);
    }

    public static function configuredEmail(): ?string
    {
        $email = trim((string) config('statamic-booking.native.host_email'));

        return $email === '' ? null : $email;
    }

    public static function fallbackName(): string
    {
        return (string) (config('app.name') ?: 'Host');
    }

    /** The timezone of the site's own (default) host, for what is not about one host: page defaults, dates in a list. */
    public static function siteTimezone(): string
    {
        return Schedule::forHost(self::default())->timezone;
    }

    /** @return HasOne<Schedule, $this> */
    public function schedule(): HasOne
    {
        return $this->hasOne(Schedule::class, 'host_id');
    }

    public function scheduleRow(): Schedule
    {
        return Schedule::forHost($this);
    }
}

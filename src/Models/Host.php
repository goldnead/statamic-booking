<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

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

    /**
     * Where this host is told about its own bookings and calendars. The default host keeps using `native.host_email`
     * as before; another host uses their own address and falls back to it.
     */
    public function notificationEmail(?int $defaultId = null): ?string
    {
        $configured = (string) self::configuredEmail();
        $own = trim((string) $this->email);
        $email = $this->id === ($defaultId ?? self::default()->id) ? ($configured !== '' ? $configured : $own) : ($own !== '' ? $own : $configured);

        return $email === '' ? null : $email;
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

    /** The host id a `?host=` query names, when that host exists (null: all hosts). */
    public static function chosen(mixed $query): ?int
    {
        return is_scalar($query) && $query !== '' && self::query()->whereKey((int) $query)->exists() ? (int) $query : null;
    }

    /**
     * Every host as `{value, label}` for a select in the Control Panel.
     *
     * @return list<array{value: int, label: string}>
     */
    public static function choices(): array
    {
        return static::query()->orderBy('id')->get(['id', 'name'])
            ->map(fn (self $host) => ['value' => $host->id, 'label' => $host->name])->all();
    }

    /**
     * The event types this host takes: its single and group types, and the collective types it takes part in.
     *
     * @return Builder<EventType>
     */
    public function eventTypeQuery(): Builder
    {
        $pivot = Booking::tableName().'_event_type_hosts';

        return EventType::query()->where(fn (Builder $query) => $query
            ->where(fn (Builder $own) => $own->where('kind', '!=', EventType::KIND_COLLECTIVE)->forHost($this))
            ->orWhereIn('id', DB::table($pivot)->where('host_id', $this->id)->select('event_type_id')));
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

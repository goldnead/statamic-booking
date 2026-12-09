<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One calendar of a connected Google account. Ticked ones (`read_busy`) close the slots they
 * cover; exactly one (`is_target`) receives the bookings as events.
 *
 * @property int $id
 * @property int $google_id
 * @property string $calendar_id
 * @property string|null $summary
 * @property bool $is_primary
 * @property bool $writable Whether the account may create events in it (owner or writer).
 * @property bool $read_busy
 * @property bool $is_target
 * @property list<array{string, string}>|null $busy
 * @property CarbonImmutable|null $fetched_at
 * @property CarbonImmutable|null $attempted_at
 * @property string|null $last_error
 * @property GoogleConnection $account
 * @property CarbonImmutable|null $updated_at
 */
class GoogleCalendarEntry extends Model
{
    protected $fillable = [
        'google_id', 'calendar_id', 'summary', 'is_primary', 'writable', 'read_busy', 'is_target',
        'busy', 'fetched_at', 'attempted_at', 'last_error',
    ];

    protected $attributes = ['is_primary' => false, 'writable' => false, 'read_busy' => false, 'is_target' => false];

    public function getTable(): string
    {
        return Booking::tableName().'_google_calendars';
    }

    /** @return BelongsTo<GoogleConnection, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class, 'google_id');
    }

    /**
     * The calendars whose busy times count: ticked, on an account that still exists.
     *
     * @return Collection<int, GoogleCalendarEntry>
     */
    public static function reading(?Host $host = null): Collection
    {
        if (! GoogleConnection::tablesExist()) {
            return new Collection;
        }

        $query = static::query()->where('read_busy', true)->whereHas('account')->with('account');
        if ($host !== null) {
            $query->whereHas('account', fn ($query) => $query->forHost($host));
        }

        /** @var Collection<int, GoogleCalendarEntry> $entries */
        $entries = $query->orderBy('id')->get();

        return $entries;
    }

    /** The calendar a host's bookings are written to (the default host's without one), when there is one the account may write to. */
    public static function target(?Host $host = null): ?self
    {
        $entry = static::selected($host);

        return $entry !== null && $entry->account->isConnected() ? $entry : null;
    }

    /**
     * The target of every host that has one the account may write to.
     *
     * @return Collection<int, static>
     */
    public static function targets(): Collection
    {
        if (! GoogleConnection::tablesExist()) {
            return new Collection;
        }

        return static::query()->where('is_target', true)->whereHas('account')->with('account')->orderBy('id')->get()
            ->filter(fn (self $entry) => $entry->account->isConnected())->values();
    }

    /** The calendar a host chose as target, even when its account needs to be connected again. */
    public static function selected(?Host $host = null): ?self
    {
        if (! GoogleConnection::tablesExist()) {
            return null;
        }

        $host ??= Host::default();

        return static::query()->where('is_target', true)
            ->whereHas('account', fn ($query) => $query->forHost($host))->with('account')->first();
    }

    /** Whether new and changed bookings of this host are to be written to Google right now. */
    public static function writes(?Host $host = null): bool
    {
        return static::target($host) !== null;
    }

    /** @param  Builder<static>  $query */
    public function scopeForAccount(Builder $query, GoogleConnection $account): void
    {
        $query->where('google_id', $account->id);
    }

    public function label(): string
    {
        return $this->summary ?: $this->calendar_id;
    }

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'writable' => 'boolean',
            'read_busy' => 'boolean',
            'is_target' => 'boolean',
            'busy' => 'array',
            'fetched_at' => UtcDateTime::class,
            'attempted_at' => UtcDateTime::class,
        ];
    }
}

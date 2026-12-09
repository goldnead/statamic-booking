<?php

namespace Goldnead\StatamicBooking\Models;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One calendar collection of a CalDAV account. Ticked ones (`read_busy`) close the slots they cover;
 * exactly one (`is_target`) receives the bookings as events.
 *
 * @property int $id
 * @property int $caldav_id
 * @property string $url
 * @property string|null $summary
 * @property bool $writable Whether the server grants the current user the right to add events.
 * @property bool $read_busy
 * @property bool $is_target
 * @property list<array{string, string}>|null $busy
 * @property CarbonImmutable|null $fetched_at
 * @property CarbonImmutable|null $attempted_at
 * @property string|null $last_error
 * @property string|null $ctag
 * @property CarbonImmutable|null $window_to
 * @property CalDavConnection $account
 * @property CarbonImmutable|null $updated_at
 */
class CalDavCalendarEntry extends Model
{
    protected $fillable = [
        'caldav_id', 'url', 'summary', 'writable', 'read_busy', 'is_target',
        'busy', 'fetched_at', 'attempted_at', 'last_error', 'ctag', 'window_to',
    ];

    protected $attributes = ['writable' => false, 'read_busy' => false, 'is_target' => false];

    public function getTable(): string
    {
        return Booking::tableName().'_caldav_calendars';
    }

    /** @return BelongsTo<CalDavConnection, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CalDavConnection::class, 'caldav_id');
    }

    /**
     * The calendars whose busy times count: ticked, on an account that still exists.
     *
     * @return Collection<int, CalDavCalendarEntry>
     */
    public static function reading(?Host $host = null): Collection
    {
        if (! CalDavConnection::tablesExist()) {
            return new Collection;
        }

        $query = static::query()->where('read_busy', true)->whereHas('account')->with('account');
        if ($host !== null) {
            $query->whereHas('account', fn ($query) => $query->forHost($host));
        }

        /** @var Collection<int, CalDavCalendarEntry> $entries */
        $entries = $query->orderBy('id')->get();

        return $entries;
    }

    /** The calendar bookings are written to, when there is one the account may write to. */
    public static function target(): ?self
    {
        $entry = self::selected();

        return $entry !== null && $entry->writable && $entry->account->isConnected() ? $entry : null;
    }

    public static function selected(): ?self
    {
        return CalDavConnection::tablesExist()
            ? static::query()->where('is_target', true)->whereHas('account')->with('account')->first()
            : null;
    }

    /** Whether new and changed bookings are to be written to CalDAV right now. */
    public static function writes(): bool
    {
        return static::target() !== null;
    }

    /** @param  Builder<static>  $query */
    public function scopeForAccount(Builder $query, CalDavConnection $account): void
    {
        $query->where('caldav_id', $account->id);
    }

    public function label(): string
    {
        return $this->summary ?: $this->url;
    }

    protected function casts(): array
    {
        return [
            'writable' => 'boolean',
            'read_busy' => 'boolean',
            'is_target' => 'boolean',
            'busy' => 'array',
            'fetched_at' => UtcDateTime::class,
            'attempted_at' => UtcDateTime::class,
            'window_to' => UtcDateTime::class,
        ];
    }
}

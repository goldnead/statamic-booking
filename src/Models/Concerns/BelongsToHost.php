<?php

namespace Goldnead\StatamicBooking\Models\Concerns;

use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row that belongs to one host. A row without `host_id` (made before hosts existed, or by a caller that does
 * not know them yet) belongs to the default host, so nothing that exists is lost to a filter.
 */
trait BelongsToHost
{
    /**
     * A new row without a host belongs to the default host. Without this the unique index on (host_id, date)
     * of the overrides would not hold for new rows (NULL is never equal to NULL in a unique index).
     */
    public static function bootBelongsToHost(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('host_id') === null) {
                $model->setAttribute('host_id', Host::default()->id);
            }
        });
    }

    /** The timezone of the host this row belongs to (the default host's for a row without one). */
    public function hostTimezone(): string
    {
        return Schedule::forHost($this->host ?? Host::default())->timezone;
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class, 'host_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForHost(Builder $query, Host $host, ?int $defaultHostId = null): Builder
    {
        $defaultHostId ??= Host::default()->id;
        $table = $this->getTable();

        return $query->where(function (Builder $query) use ($host, $defaultHostId, $table): void {
            $query->where($table.'.host_id', $host->id);
            if ($host->id === $defaultHostId) {
                $query->orWhereNull($table.'.host_id');
            }
        });
    }
}

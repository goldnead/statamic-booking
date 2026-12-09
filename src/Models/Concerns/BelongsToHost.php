<?php

namespace Goldnead\StatamicBooking\Models\Concerns;

use Goldnead\StatamicBooking\Models\Host;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row that belongs to one host. A row without `host_id` (made before hosts existed, or by a caller that does
 * not know them yet) belongs to the default host, so nothing that exists is lost to a filter.
 */
trait BelongsToHost
{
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

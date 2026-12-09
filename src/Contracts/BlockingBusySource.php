<?php

namespace Goldnead\StatamicBooking\Contracts;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;

/**
 * A busy source that can tell when its data cannot be trusted. While it says so and
 * `native.feeds.when_unhealthy` is `block`, online booking stays closed
 * ({@see FeedHealth::anyBlocking}).
 *
 * A further source (CalDAV for iCloud, say) implements this next to {@see BusySource} and is tagged
 * `statamic-booking.busy-sources` like the others; nothing else needs to know about it.
 */
interface BlockingBusySource extends BusySource
{
    /** Whether this source is unhealthy right now and, by the configured policy, closes every slot. */
    public function blocking(?CarbonImmutable $now = null): bool;
}

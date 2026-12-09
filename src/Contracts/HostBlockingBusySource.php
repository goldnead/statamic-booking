<?php

namespace Goldnead\StatamicBooking\Contracts;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Host;

/**
 * A blocking source that knows whose calendar it reads, like {@see HostBusySource} for the busy times: the booking page of
 * one host only asks whether the sources of that host close its slots, so a broken calendar of host A never shows
 * "booking is unavailable" on the page of host B. A source that only implements {@see BlockingBusySource} is treated as
 * belonging to nobody in particular: when it is unhealthy, it closes the page of every host.
 */
interface HostBlockingBusySource extends BlockingBusySource, HostBusySource
{
    /** Whether this source is unhealthy for this host right now and, by the configured policy, closes the host's slots. */
    public function blockingForHost(Host $host, ?CarbonImmutable $now = null): bool;
}

<?php

namespace Goldnead\StatamicBooking\Contracts;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Host;

/**
 * A busy source that knows whose calendar it reads. The slot finder asks it for one host at a time, so the
 * calendar of host A never blocks the times of host B. A source that only implements {@see BusySource} is
 * treated as belonging to nobody in particular: its busy times count for every host.
 */
interface HostBusySource extends BusySource
{
    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    public function busyForHost(Host $host, CarbonImmutable $from, CarbonImmutable $to): array;
}

<?php

namespace Goldnead\StatamicBooking\Contracts;

use Carbon\CarbonImmutable;

interface BusySource
{
    /** @return list<array{CarbonImmutable, CarbonImmutable}> UTC start and end pairs. */
    public function busy(CarbonImmutable $from, CarbonImmutable $to): array;
}

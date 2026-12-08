<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Native\BookingService;
use Illuminate\Console\Command;

class ReleaseHoldsCommand extends Command
{
    protected $signature = 'statamic:booking:release-holds';

    protected $description = 'Release expired booking holds without a paid payment';

    public function handle(BookingService $bookings): int
    {
        $bookings->releaseExpiredHolds();

        return self::SUCCESS;
    }
}

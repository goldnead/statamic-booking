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
        ['released' => $released, 'failed' => $failed] = $bookings->releaseExpiredHolds();

        $this->line(__('statamic-booking::native.holds_summary', ['released' => $released, 'failed' => $failed]));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

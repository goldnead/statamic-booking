<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Native\Feeds\FeedAlert;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Illuminate\Console\Command;
use Throwable;

class RefreshFeedsCommand extends Command
{
    protected $signature = 'statamic:booking:feeds';

    protected $description = 'Refresh active external booking calendars';

    public function handle(FeedFetcher $fetcher, FeedAlert $alert): int
    {
        $total = 0;
        $failed = 0;

        foreach (Feed::query()->where('active', true)->lazyById() as $feed) {
            $total++;

            try {
                $ok = $fetcher->refresh($feed);
            } catch (Throwable $exception) {
                // One broken feed must not keep the others from refreshing.
                report($exception);
                $ok = false;
            }

            if (! $ok) {
                $failed++;
            }
        }

        try {
            $alert->check();
        } catch (Throwable $exception) {
            // A failed warning must not hide the refresh result.
            report($exception);
        }

        $this->line(__('statamic-booking::cp.feeds_summary', ['total' => $total, 'ok' => $total - $failed, 'failed' => $failed]));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

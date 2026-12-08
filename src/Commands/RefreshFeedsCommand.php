<?php

namespace Goldnead\StatamicBooking\Commands;

use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Illuminate\Console\Command;

class RefreshFeedsCommand extends Command
{
    protected $signature = 'statamic:booking:feeds';

    protected $description = 'Refresh active external booking calendars';

    public function handle(FeedFetcher $fetcher): int
    {
        foreach (Feed::query()->where('active', true)->lazyById() as $feed) {
            $fetcher->refresh($feed);
        }

        return self::SUCCESS;
    }
}

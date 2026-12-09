<?php

namespace Goldnead\StatamicBooking\Actions;

use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Statamic\Actions\Action;

/**
 * Deletes a host together with what only exists for it (hours, exceptions, blocks, calendar subscriptions).
 * Refused for the default host and for a host that still has bookings, event types or connected accounts:
 * those would be left without a person (or silently handed to the default host).
 */
class DeleteHost extends Action
{
    protected static $handle = 'statamic_booking_delete_host';

    protected $icon = 'trash';

    protected $dangerous = true;

    public static function title(): string
    {
        return __('statamic-booking::cp.delete_host');
    }

    public function buttonText(): string
    {
        return static::title();
    }

    public function confirmationText(): string
    {
        return __('statamic-booking::cp.delete_host_confirm');
    }

    public function visibleTo($item): bool
    {
        return $item instanceof Host;
    }

    public function authorize($user, $item): bool
    {
        return $user->can('manage booking setup') && $this->visibleTo($item);
    }

    /** Why this host cannot be deleted, or null when it can. */
    public static function blocker(Host $host): ?string
    {
        if (Host::default()->is($host)) {
            return __('statamic-booking::cp.host_is_default');
        }

        $prefix = Booking::tableName();
        $hasBookings = Booking::query()->where('host_id', $host->id)->exists()
            || GroupSession::query()->where('host_id', $host->id)->exists()
            || (Schema::hasTable($prefix.'_booking_hosts') && DB::table($prefix.'_booking_hosts')->where('host_id', $host->id)->exists());
        if ($hasBookings) {
            return __('statamic-booking::cp.host_has_bookings');
        }

        if ($host->eventTypeQuery()->exists()) {
            return __('statamic-booking::cp.host_has_event_types');
        }

        foreach ([GoogleConnection::class, MicrosoftConnection::class, CalDavConnection::class] as $account) {
            if ($account::query()->where('host_id', $host->id)->exists()) {
                return __('statamic-booking::cp.host_has_accounts');
            }
        }

        return null;
    }

    public function run($items, $values): void
    {
        Schedule::ensureLockRow();
        DB::transaction(function () use ($items): void {
            Schedule::lockCurrent();
            $host = $items->first();
            if ($message = self::blocker($host)) {
                throw new RuntimeException($message);
            }

            Override::query()->where('host_id', $host->id)->delete();
            Block::query()->where('host_id', $host->id)->delete();
            Feed::query()->where('host_id', $host->id)->delete();
            Schedule::query()->where('host_id', $host->id)->delete();
            $host->delete();
        });
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Google;

use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Illuminate\Contracts\Queue\ShouldQueue;

class GoogleWriter implements CalendarWriter
{
    public function __construct(private readonly GoogleEventSync $events) {}

    public function key(): string
    {
        return 'google';
    }

    public function selected(): ?array
    {
        $entry = GoogleCalendarEntry::selected();

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->email, 'calendar' => $entry->label(),
        ];
    }

    public function select(?int $id): void
    {
        if (! GoogleConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            GoogleCalendarEntry::query()->whereHas('account')->findOrFail($id)->update(['is_target' => true]);
        }

        GoogleCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->update(['is_target' => false]);
    }

    public function writes(): bool
    {
        return GoogleCalendarEntry::writes();
    }

    public function job(string $externalId): ShouldQueue
    {
        return new SyncGoogleEvent($externalId);
    }

    public function hasMapping(string $externalId): bool
    {
        return GoogleConnection::tablesExist() && GoogleEvent::query()->where('booking_external_id', $externalId)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (GoogleConnection::tablesExist()) {
            foreach (GoogleEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $externalId): void
    {
        if (GoogleConnection::tablesExist()) {
            $this->events->removePrevious($externalId);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && GoogleConnection::tablesExist()) {
            GoogleEvent::query()->whereIn('booking_external_id', $externalIds)->delete();
        }
    }
}

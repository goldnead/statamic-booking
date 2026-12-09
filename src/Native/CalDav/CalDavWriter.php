<?php

namespace Goldnead\StatamicBooking\Native\CalDav;

use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Illuminate\Contracts\Queue\ShouldQueue;

class CalDavWriter implements CalendarWriter
{
    public function __construct(private readonly CalDavEventSync $events) {}

    public function key(): string
    {
        return 'caldav';
    }

    public function selected(): ?array
    {
        $entry = CalDavCalendarEntry::selected();

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->displayName(), 'calendar' => $entry->label(),
        ];
    }

    public function select(?int $id): void
    {
        if (! CalDavConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            CalDavCalendarEntry::query()->whereHas('account')->findOrFail($id)->update(['is_target' => true]);
        }

        CalDavCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->update(['is_target' => false]);
    }

    public function writes(): bool
    {
        return CalDavCalendarEntry::writes();
    }

    public function job(string $externalId): ShouldQueue
    {
        return new SyncCalDavEvent($externalId);
    }

    public function hasMapping(string $externalId): bool
    {
        return CalDavConnection::tablesExist() && CalDavEvent::query()->where('booking_external_id', $externalId)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (CalDavConnection::tablesExist()) {
            foreach (CalDavEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $externalId): void
    {
        if (CalDavConnection::tablesExist()) {
            $this->events->removePrevious($externalId);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && CalDavConnection::tablesExist()) {
            CalDavEvent::query()->whereIn('booking_external_id', $externalIds)->delete();
        }
    }
}

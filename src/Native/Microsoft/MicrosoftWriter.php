<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Illuminate\Contracts\Queue\ShouldQueue;

class MicrosoftWriter implements CalendarWriter
{
    public function __construct(private readonly MicrosoftEventSync $events) {}

    public function key(): string
    {
        return 'microsoft';
    }

    public function selected(): ?array
    {
        $entry = MicrosoftCalendarEntry::selected();

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->email, 'calendar' => $entry->label(),
        ];
    }

    public function select(?int $id): void
    {
        if (! MicrosoftConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            MicrosoftCalendarEntry::query()->whereHas('account')->findOrFail($id)->update(['is_target' => true]);
        }

        MicrosoftCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->update(['is_target' => false]);
    }

    public function writes(): bool
    {
        return MicrosoftCalendarEntry::writes();
    }

    public function job(string $externalId): ShouldQueue
    {
        return new SyncMicrosoftEvent($externalId);
    }

    public function hasMapping(string $externalId): bool
    {
        return MicrosoftConnection::tablesExist() && MicrosoftEvent::query()->where('booking_external_id', $externalId)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (MicrosoftConnection::tablesExist()) {
            foreach (MicrosoftEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $externalId): void
    {
        if (MicrosoftConnection::tablesExist()) {
            $this->events->removePrevious($externalId);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && MicrosoftConnection::tablesExist()) {
            MicrosoftEvent::query()->whereIn('booking_external_id', $externalIds)->delete();
        }
    }
}

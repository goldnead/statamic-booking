<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\CalendarWriter;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Illuminate\Contracts\Queue\ShouldQueue;

class MicrosoftWriter implements CalendarWriter
{
    public function __construct(private readonly MicrosoftEventSync $events) {}

    public function key(): string
    {
        return 'microsoft';
    }

    public function selected(?Host $host = null): ?array
    {
        $entry = MicrosoftCalendarEntry::selected($host);

        return $entry === null ? null : [
            'id' => $entry->id, 'provider' => $this->key(), 'account' => $entry->account->email, 'calendar' => $entry->label(),
        ];
    }

    public function hostOf(int $id): Host
    {
        if (! MicrosoftConnection::tablesExist()) {
            return Host::default();
        }

        return CalendarSubject::hostOfAccount(MicrosoftCalendarEntry::query()->with('account')->findOrFail($id)->account);
    }

    public function select(?int $id, ?Host $host = null): void
    {
        if (! MicrosoftConnection::tablesExist()) {
            return;
        }

        if ($id !== null) {
            $entry = MicrosoftCalendarEntry::query()->whereHas('account')->with('account')->findOrFail($id);
            $host = CalendarSubject::hostOfAccount($entry->account);
            $entry->update(['is_target' => true]);
        }

        // Only this host's other targets go: the targets of other hosts stay.
        MicrosoftCalendarEntry::query()->where('is_target', true)->when($id !== null, fn ($query) => $query->whereKeyNot($id))
            ->whereHas('account', fn ($query) => $query->forHost(TargetCalendar::host($host)))
            ->update(['is_target' => false]);
    }

    public function writes(?Host $host = null): bool
    {
        return MicrosoftCalendarEntry::writes($host);
    }

    public function catchUpSince(?Host $host = null): ?CarbonImmutable
    {
        return MicrosoftCalendarEntry::target($host)?->account->catch_up_since;
    }

    public function job(string $key): ShouldQueue
    {
        return new SyncMicrosoftEvent($key);
    }

    public function hasMapping(string $key): bool
    {
        return MicrosoftConnection::tablesExist() && MicrosoftEvent::query()->where('booking_external_id', $key)->exists();
    }

    public function mappedBookings(): iterable
    {
        if (MicrosoftConnection::tablesExist()) {
            foreach (MicrosoftEvent::query()->select('id', 'booking_external_id')->lazyById() as $mapping) {
                yield $mapping->booking_external_id;
            }
        }
    }

    public function remove(string $key): void
    {
        if (MicrosoftConnection::tablesExist()) {
            $this->events->removePrevious($key);
        }
    }

    public function forget(array $externalIds): void
    {
        if ($externalIds !== [] && MicrosoftConnection::tablesExist()) {
            MicrosoftEvent::query()->whereIn('booking_external_id', CalendarSubject::keysOfBookings($externalIds))->delete();
        }
    }
}

<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\BookingEventDetails;
use Illuminate\Support\Str;

class MicrosoftEventSync
{
    public function __construct(private readonly MicrosoftClient $client) {}

    public function sync(string $externalId): void
    {
        $target = MicrosoftCalendarEntry::target();
        if ($target === null) {
            return;
        }

        $account = $target->account;
        $booking = Booking::query()->where('external_id', $externalId)->first();
        $payload = $booking === null ? null : $this->payload($booking);
        $mapping = MicrosoftEvent::query()->where('booking_external_id', $externalId)->first();

        if ($payload === null) {
            if ($mapping !== null) {
                $this->remove($mapping);
                $this->clearError($account);
            }

            return;
        }

        if ($mapping !== null && ! $this->sameCalendar($mapping, $target)) {
            $this->remove($mapping);
            $mapping = null;
        }

        // Save the request before the POST. On timeout, retry with the same transactionId
        // and payload even if the booking changed since then. A return to a previous target
        // gets a fresh ID because the old mapping was removed with its event.
        // https://learn.microsoft.com/graph/api/resources/event
        $mapping ??= MicrosoftEvent::create([
            'booking_external_id' => $externalId,
            'microsoft_id' => $account->id,
            'calendar_id' => $target->calendar_id,
            'transaction_id' => (string) Str::uuid(),
            'state_hash' => '',
            'pending_payload' => $payload,
        ]);
        $id = $this->completeInsert($mapping, $account);
        $hash = $this->hash($payload);
        if ($mapping->state_hash !== $hash) {
            try {
                $this->client->patchEvent($account, $id, $payload);
            } catch (MicrosoftException $e) {
                // A manual deletion in Outlook is treated like one in Google Calendar.
                if (! in_array($e->status, [404, 410], true)) {
                    throw $e;
                }
            }

            $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);
        }

        $this->clearError($account);
    }

    public function isCurrent(Booking $booking, ?MicrosoftEvent $mapping, MicrosoftCalendarEntry $target): bool
    {
        $payload = $this->payload($booking);

        if ($payload === null) {
            return $mapping === null;
        }

        return $mapping !== null && $mapping->microsoft_event_id !== null
            && $this->sameCalendar($mapping, $target) && $mapping->state_hash === $this->hash($payload);
    }

    public function removePrevious(string $externalId): void
    {
        $mapping = MicrosoftEvent::query()->where('booking_external_id', $externalId)->first();
        if ($mapping !== null) {
            $this->remove($mapping);
        }
    }

    private function remove(MicrosoftEvent $mapping): void
    {
        $account = MicrosoftConnection::query()->find($mapping->microsoft_id);
        if ($account !== null) {
            try {
                // If Graph may have accepted the POST before a timeout, obtain its ID first.
                $id = $this->completeInsert($mapping, $account);
                $this->client->deleteEvent($account, $id);
            } catch (MicrosoftException $e) {
                $this->recordError($account, $e->getMessage());

                throw $e;
            }
            $this->clearError($account);
        }

        $mapping->delete();
    }

    private function completeInsert(MicrosoftEvent $mapping, MicrosoftConnection $account): string
    {
        if ($mapping->microsoft_event_id !== null) {
            return $mapping->microsoft_event_id;
        }

        $payload = $mapping->pending_payload ?? throw new MicrosoftException(__('statamic-booking::cp.microsoft_invalid_response'));
        try {
            $id = $this->client->insertEvent($account, $mapping->calendar_id, $payload + ['transactionId' => $mapping->transaction_id]);
        } catch (MicrosoftException $e) {
            // A definitive rejection on the first attempt did not create an Outlook event.
            // When any earlier result could have been lost, keep the same transactionId.
            if ($mapping->wasRecentlyCreated && in_array($e->status, [400, 403, 404, 422], true)) {
                $mapping->delete();
            }

            throw $e;
        }
        $mapping->update([
            'microsoft_event_id' => $id,
            'pending_payload' => null,
            'state_hash' => $this->hash($payload),
            'synced_at' => CarbonImmutable::now(),
        ]);

        return $id;
    }

    /** @return array<string, mixed>|null */
    private function payload(Booking $booking): ?array
    {
        $start = $booking->scheduled_at;
        if ($start === null || ! $booking->isNative() || $booking->isCancelled()
            || ! in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED, Booking::STATUS_REQUESTED], true)) {
            return null;
        }

        $requested = $booking->status === Booking::STATUS_REQUESTED;
        $details = (new BookingEventDetails)->forBooking($booking, $requested);
        $start = $start->utc();
        $end = $start->addMinutes($booking->duration_minutes ?? 0);

        // Text body, no attendees: the addon sends the guest a separate mail with an ICS.
        // https://learn.microsoft.com/graph/api/resources/itembody
        // https://learn.microsoft.com/graph/api/resources/datetimetimezone
        return [
            'subject' => $details['summary'],
            'body' => ['contentType' => 'text', 'content' => $details['description']],
            'location' => ['displayName' => $details['location'] ?? ''],
            'start' => ['dateTime' => $start->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $end->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'],
            'showAs' => $requested ? 'tentative' : (config('statamic-booking.native.microsoft.mark_busy') ? 'busy' : 'free'),
            'isReminderOn' => false,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function hash(array $payload): string
    {
        return sha1((string) json_encode($payload));
    }

    private function sameCalendar(MicrosoftEvent $mapping, MicrosoftCalendarEntry $target): bool
    {
        return $mapping->microsoft_id === $target->microsoft_id && $mapping->calendar_id === $target->calendar_id;
    }

    public function recordError(MicrosoftConnection $account, string $message): void
    {
        $account->update(['write_error' => mb_substr($message, 0, 500), 'write_failed_at' => CarbonImmutable::now()]);
    }

    private function clearError(MicrosoftConnection $account): void
    {
        if ($account->write_error !== null) {
            $account->update(['write_error' => null, 'write_failed_at' => null]);
        }
    }
}

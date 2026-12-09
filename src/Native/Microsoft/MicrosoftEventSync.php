<?php

namespace Goldnead\StatamicBooking\Native\Microsoft;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\Calendars\CalendarSubject;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MicrosoftEventSync
{
    private const TEAMS_FIELDS = ['isOnlineMeeting' => true, 'onlineMeetingProvider' => 'teamsForBusiness'];

    public function __construct(private readonly MicrosoftClient $client) {}

    /** @param  string  $externalId  The key of the event: a booking's `external_id`, `session-{id}` or `{external_id}#{host_id}`. */
    public function sync(string $externalId): void
    {
        $subject = CalendarSubject::resolve($externalId);
        // The event goes to the target of the subject's host: a host without one has nothing to do.
        // A key whose booking is gone has no host of its own (the default host stands in): its event only has to go, from the
        // account that holds it, and the default host's account is neither written to nor cleared of an error because of it.
        $target = $subject->hostKnown ? MicrosoftCalendarEntry::target($subject->host) : null;
        if ($target === null) {
            // An event that must go is taken out of the account that holds it, whoever the host is.
            if ($this->payloadFor($subject) === null) {
                $this->removePrevious($externalId);
            }

            return;
        }

        $account = $target->account;
        // The Teams link belongs to one booking: a session or a participant's event has none.
        $booking = $subject->conferenceBooking();
        $payload = $this->payloadFor($subject);
        $mapping = MicrosoftEvent::query()->where('booking_external_id', $externalId)->first();

        if ($payload === null) {
            if ($mapping !== null) {
                // The account that holds the event is the one shown to work, after a change of host not the current target's.
                $holder = MicrosoftConnection::query()->find($mapping->microsoft_id) ?? $account;
                $this->remove($mapping);
                $this->clearError($holder);
            }

            return;
        }

        if ($mapping !== null && ! $this->sameCalendar($mapping, $target)) {
            // Like Google: an old account that cannot be reached (reauth, revoked) must not block the new target.
            $this->remove($mapping, tolerant: true);
            $mapping = null;
        }

        // Save the request before the POST. On timeout, retry with the same transactionId
        // and payload even if the booking changed since then. A return to a previous target
        // gets a fresh ID because the old mapping was removed with its event.
        // https://learn.microsoft.com/graph/api/resources/event
        // The Teams request rides along with the create call (and is stored with it, so a retry sends the same).
        $teamsFor = $booking !== null && Conference::needsLink($booking, Conference::TEAMS) ? $booking : null;
        $needsTeams = $teamsFor !== null;
        $created = $payload + ($needsTeams ? self::TEAMS_FIELDS : []);
        $mapping ??= MicrosoftEvent::create([
            'booking_external_id' => $externalId,
            'microsoft_id' => $account->id,
            'calendar_id' => $target->calendar_id,
            'transaction_id' => (string) Str::uuid(),
            'state_hash' => '',
            'pending_payload' => $created,
        ]);
        // A retry whose stored request was cleared after a definitive rejection sends the current state again.
        if ($mapping->microsoft_event_id === null && $mapping->pending_payload === null) {
            $mapping->update(['pending_payload' => $created]);
        }
        $id = $this->completeInsert($mapping, $account);
        $hash = $this->hash($payload);
        $gone = false;
        if ($mapping->state_hash !== $hash) {
            try {
                $this->client->patchEvent($account, $id, $payload);
            } catch (MicrosoftException $e) {
                // A manual deletion in Outlook is treated like one in Google Calendar.
                if (! in_array($e->status, [404, 410], true)) {
                    throw $e;
                }
                $gone = true;
            }

            $mapping->update(['state_hash' => $hash, 'synced_at' => CarbonImmutable::now()]);
        }

        if ($teamsFor !== null && ! $gone) {
            $this->finishTeams($teamsFor, $account, $id);
        }

        $this->clearError($account);
    }

    /**
     * Teams through the event: `isOnlineMeeting: true` with `onlineMeetingProvider: "teamsForBusiness"` on create
     * (https://learn.microsoft.com/graph/api/user-post-events) or update (https://learn.microsoft.com/graph/api/event-update);
     * the join link is `onlineMeeting.joinUrl` of the event (https://learn.microsoft.com/graph/api/resources/event).
     * Graph sets `onlineMeeting` once and does not change it again, so the fields are only ever sent while no link is known.
     * A personal Microsoft account cannot make a Teams meeting with `teamsForBusiness`: that is not verified here
     * (no such account was at hand); it shows as `teams_unavailable` when Graph answers without a join link.
     */
    private function finishTeams(Booking $booking, MicrosoftConnection $account, string $id): void
    {
        $info = $this->client->onlineMeeting($account, $id);
        if ($info['join_url'] === null && ! $info['enabled']) {
            // The event exists without an online meeting (made while the booking was only requested).
            // Graph lists `isOnlineMeeting` and `onlineMeetingProvider` among the writable properties of an event update and
            // shows both in its PATCH example (https://learn.microsoft.com/graph/api/event-update, read on 2026-12-09), but
            // does not promise that an event made without a meeting can still become one. So the answer is read again, and
            // a refusal or an answer without a meeting ends as `teams_unavailable`, never as a job that fails over and over.
            try {
                $this->client->patchEvent($account, $id, self::TEAMS_FIELDS);
            } catch (MicrosoftException $e) {
                if ($e->retryable || in_array($e->status, [404, 410], true)) {
                    throw $e;
                }

                Conference::record($booking, ['provider' => Conference::TEAMS, 'status' => 'failed', 'error' => 'teams_unavailable']);

                return;
            }
            $info = $this->client->onlineMeeting($account, $id);
        }

        if ($info['join_url'] !== null) {
            Conference::record($booking, ['provider' => Conference::TEAMS, 'status' => 'ok', 'error' => null], $info['join_url']);
        } elseif ($info['enabled']) {
            Conference::record($booking, ['provider' => Conference::TEAMS, 'status' => 'pending', 'error' => null]);
        } else {
            Conference::record($booking, ['provider' => Conference::TEAMS, 'status' => 'failed', 'error' => 'teams_unavailable']);
        }
    }

    public function isCurrent(CalendarSubject $subject, ?MicrosoftEvent $mapping, MicrosoftCalendarEntry $target): bool
    {
        $payload = $this->payloadFor($subject);

        if ($payload === null) {
            return $mapping === null;
        }

        $booking = $subject->conferenceBooking();

        return $mapping !== null && $mapping->microsoft_event_id !== null
            && ($booking === null || ! Conference::needsLink($booking, Conference::TEAMS))
            && $this->sameCalendar($mapping, $target) && $mapping->state_hash === $this->hash($payload);
    }

    public function removePrevious(string $externalId): void
    {
        $mapping = MicrosoftEvent::query()->where('booking_external_id', $externalId)->first();
        if ($mapping === null) {
            return;
        }

        try {
            // The old provider is no longer the target: its account is not blamed for a failure.
            $this->remove($mapping, recordErrors: false);
        } catch (MicrosoftException $e) {
            // An account that needs a new sign-in or lost its rights will not recover by itself.
            // Keeping the mapping would retry every catch-up run for ever.
            if (! $e instanceof MicrosoftReauthRequired && ! in_array($e->status, [401, 403], true)) {
                throw $e;
            }

            Log::warning('statamic-booking: an old Outlook event could not be removed any more and was left behind.', [
                'booking_external_id' => $externalId,
                'status' => $e->status,
            ]);
            $mapping->delete();
        }
    }

    /**
     * With `$tolerant` (the target moved) an old account that cannot be reached must not hold up
     * the new event: it is reported and the old event is left behind, as Google does.
     */
    private function remove(MicrosoftEvent $mapping, bool $tolerant = false, bool $recordErrors = true): void
    {
        if ($mapping->microsoft_event_id === null && $mapping->pending_payload === null) {
            // The request was dropped after a definitive rejection: there is nothing to delete.
            $mapping->delete();

            return;
        }

        $account = MicrosoftConnection::query()->find($mapping->microsoft_id);
        if ($account !== null) {
            try {
                // If Graph may have accepted the POST before a timeout, obtain its ID first.
                $id = $this->completeInsert($mapping, $account);
                $this->client->deleteEvent($account, $id);
            } catch (MicrosoftException $e) {
                if ($tolerant) {
                    report($e);
                    $mapping->delete();

                    return;
                }
                if ($recordErrors) {
                    $this->recordError($account, $e->getMessage());
                }

                throw $e;
            }
            if ($recordErrors) {
                $this->clearError($account);
            }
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
            if ($e->retryable) {
                throw $e;
            }

            // A definitive rejection on the first attempt did not create an Outlook event.
            // When any earlier result could have been lost, keep the same transactionId.
            if ($mapping->wasRecentlyCreated && in_array($e->status, [400, 403, 404, 422], true)) {
                $mapping->delete();

                throw $e;
            }

            // A retry that is rejected (a duplicate, say) may mean the lost first request did create the event.
            $id = $e instanceof MicrosoftReauthRequired ? null : $this->findLostEvent($account, $mapping, $payload);
            if ($id === null) {
                // No guest data stays behind. The next run sends the current state again.
                $mapping->update(['pending_payload' => null]);

                throw $e;
            }
        }
        $mapping->update([
            'microsoft_event_id' => $id,
            'pending_payload' => null,
            'state_hash' => $this->hash($payload),
            'synced_at' => CarbonImmutable::now(),
        ]);

        return $id;
    }

    /**
     * Graph documents `transactionId` as protection against duplicate creates after a client timeout,
     * but not what a repeated POST answers. So after a rejected retry the event is looked up in the
     * booking's time window and matched by its transactionId.
     * https://learn.microsoft.com/graph/api/resources/event
     *
     * @param  array<string, mixed>  $payload
     */
    private function findLostEvent(MicrosoftConnection $account, MicrosoftEvent $mapping, array $payload): ?string
    {
        try {
            $start = CarbonImmutable::parse($payload['start']['dateTime'], 'UTC');
            $end = CarbonImmutable::parse($payload['end']['dateTime'], 'UTC');

            return $this->client->findEventByTransaction($account, $mapping->calendar_id, $start->subMinute(), $end->addMinute(), $mapping->transaction_id);
        } catch (MicrosoftException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function payloadFor(CalendarSubject $subject): ?array
    {
        $details = $subject->details('microsoft');
        if ($details === null) {
            return null;
        }

        $requested = $details['tentative'];
        $start = $details['start'];
        $end = $details['end'];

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
        // The Teams fields are sent once, with the create call: they are not part of the state.
        return sha1((string) json_encode(array_diff_key($payload, self::TEAMS_FIELDS)));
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

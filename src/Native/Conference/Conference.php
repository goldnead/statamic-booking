<?php

namespace Goldnead\StatamicBooking\Native\Conference;

use Closure;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Native\Calendars\TargetCalendar;
use Goldnead\StatamicBooking\Native\Mail\ConferenceFailedMail;
use Goldnead\StatamicBooking\Native\Mail\MeetingLinkMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Which video conference a booking wants, what became of it, and the one place that writes the result.
 *
 * The provider is read from the booking's snapshot of the event type (`type_snapshot.conference_provider`), so
 * a later change of the event type does not turn old appointments into Zoom meetings.
 *
 * `meta.conference` is `{provider, id?, status: ok|pending|failed|deleted, error?, hash?, created_at}`.
 * The link itself stays in `bookings.meeting_url`, where mails, the ICS, the manage page and the calendars
 * already read it.
 */
final class Conference
{
    public const NONE = 'none';

    public const LINK = 'link';

    public const ZOOM = 'zoom';

    public const MEET = 'google_meet';

    public const TEAMS = 'teams';

    /** Providers that make a meeting of their own per booking. */
    public const API = [self::ZOOM, self::MEET, self::TEAMS];

    /** Error codes that mend themselves once the host sets the integration up. */
    public const SETUP_ERRORS = ['zoom_not_configured', 'zoom_rejected', 'no_google_target', 'no_microsoft_target'];

    /** Errors that are tried again after a pause instead of at once (the setup cannot be read, only tried). */
    public const RETRY_AFTER_MINUTES = ['zoom_rejected' => 60];

    /** True while the immediate attempt runs: the mail that follows carries the link, so no extra mail is sent. */
    public static bool $inline = false;

    /** @return list<string> */
    public static function providers(): array
    {
        return [self::NONE, self::LINK, ...self::API];
    }

    public static function provider(Booking $booking): ?string
    {
        $provider = $booking->type_snapshot['conference_provider'] ?? null;

        return is_string($provider) && in_array($provider, self::API, true) ? $provider : null;
    }

    /** Whether the appointment stands: only then a meeting exists (a request waits for confirmation, a hold never gets one). */
    public static function live(Booking $booking): bool
    {
        return $booking->isNative() && ! $booking->isCancelled()
            && in_array($booking->status, [Booking::STATUS_BOOKED, Booking::STATUS_RESCHEDULED], true);
    }

    public static function wants(Booking $booking): ?string
    {
        $provider = self::provider($booking);

        return $provider !== null && self::live($booking) ? $provider : null;
    }

    /**
     * What a guest is told as the place: the meeting link, else the event type's location. A video provider that has
     * not delivered yet shows nothing instead of a fixed link left over in the event type.
     */
    public static function location(Booking $booking, ?EventType $type): ?string
    {
        if (filled($booking->meeting_url)) {
            return $booking->meeting_url;
        }

        if ($type === null || (self::provider($booking) !== null && $type->location_type === 'link')) {
            return null;
        }

        return $type->location_value;
    }

    /** @return array<string, mixed> */
    public static function state(Booking $booking): array
    {
        $state = $booking->meta['conference'] ?? [];

        return is_array($state) ? $state : [];
    }

    /** The wanted link is missing and nothing says it will never come. */
    public static function needsLink(Booking $booking, string $provider): bool
    {
        return self::wants($booking) === $provider
            && ($booking->meeting_url === null || $booking->meeting_url === '')
            && (self::state($booking)['status'] ?? null) !== 'failed';
    }

    /**
     * SEQUENCE for a calendar file about this booking (RFC 5546: a change has the same UID and a higher SEQUENCE).
     * The confirmation has 0, the mail for the n-th link change has n; a cancellation is higher than everything sent
     * so far, so the guest's calendar never drops it as old.
     */
    public static function sequence(Booking $booking, bool $cancellation = false): int
    {
        $links = max(0, (int) (self::state($booking)['links'] ?? 0));

        return $cancellation ? $links + 1 : max(1, $links);
    }

    /** Why the provider cannot work right now (a code), or null. */
    public static function problem(string $provider, ?Host $host = null): ?string
    {
        // Meet and Teams need the target of the host the booking is with (the default host's without one).
        $target = TargetCalendar::current($host)['provider'] ?? null;

        return match ($provider) {
            self::ZOOM => app(ZoomClient::class)->configured() ? null : 'zoom_not_configured',
            self::MEET => $target === 'google' ? null : 'no_google_target',
            self::TEAMS => $target === 'microsoft' ? null : 'no_microsoft_target',
            default => null,
        };
    }

    /**
     * Writes the outcome onto the booking (fresh row, merged into `meta.conference`) and sends what follows from it:
     * a short mail with the link when it arrives after the confirmation went out, a mail to the host when it
     * turns out the meeting cannot be made. `null` in `$changes` removes the key.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function record(Booking $booking, array $changes, ?string $link = null, bool $clearLink = false): void
    {
        // Only a web link goes into `meeting_url`, where mails and the manage page print it as a link.
        if ($link !== null && preg_match('#^https?://#i', $link) !== 1) {
            $link = null;
        }

        $outcome = DB::transaction(function () use ($booking, $changes, $link, $clearLink): ?array {
            $fresh = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->first();
            if ($fresh === null) {
                return null;
            }

            $meta = $fresh->meta ?? [];
            $before = self::state($fresh);
            $state = array_replace($before, $changes);
            $state['provider'] ??= self::provider($fresh) ?? $before['provider'] ?? null;
            $state['created_at'] ??= now()->utc()->toIso8601String();

            $previousUrl = $fresh->meeting_url;
            $linkArrived = $link !== null && $link !== $previousUrl;
            // Counts every change of the link that was told to a calendar: the SEQUENCE of a later calendar file is derived from it.
            if ($linkArrived) {
                $state['links'] = (int) ($before['links'] ?? 0) + 1;
            }

            // The host is told once per booking, however often the catch-up tries again after a mended setup.
            $failedNow = ($state['status'] ?? null) === 'failed' && ($before['status'] ?? null) !== 'failed' && empty($before['host_told']);
            if ($failedNow) {
                $state['host_told'] = true;
            }
            if (($state['status'] ?? null) === 'failed') {
                if (($before['status'] ?? null) !== 'failed') {
                    $state['failed_at'] = now()->utc()->toIso8601String();
                }
            } else {
                $state['failed_at'] = null;
            }
            if (($state['status'] ?? null) === 'ok') {
                $state['host_told'] = null;
                $state['detail'] = null;
            }

            $state = array_filter($state, fn ($value) => $value !== null);
            $meta['conference'] = $state;

            $values = ['meta' => $meta];
            if ($link !== null) {
                $values['meeting_url'] = $link;
            } elseif ($clearLink) {
                $values['meeting_url'] = null;
            }
            // Not written means not recorded: better an error the caller reports than a silent "ok" that is not on the row.
            if ($fresh->update($values) !== true) {
                throw new RuntimeException('The conference state of booking '.$fresh->external_id.' could not be saved.');
            }

            return [
                'link_arrived' => $linkArrived,
                'failed_now' => $failedNow,
            ];
        });

        if ($outcome === null) {
            return;
        }

        $booking->refresh();

        if ($outcome['link_arrived'] && ! self::$inline) {
            self::sendLinkMail($booking);
        }
        if ($outcome['failed_now']) {
            self::sendFailedMail($booking);
        }
    }

    /** A settled failure, from a job: `$final` false keeps the booking pending so the catch-up tries again. */
    public static function fail(string $externalId, string $error, bool $final, ?string $detail = null): void
    {
        $booking = Booking::query()->where('external_id', $externalId)->first();
        if ($booking === null || self::provider($booking) === null) {
            return;
        }

        // A meeting that works stays working: a failed update (a moved time) is shown as an error, not as "no meeting".
        if ((self::state($booking)['status'] ?? null) === 'ok' && $booking->meeting_url !== null) {
            self::record($booking, ['error' => mb_substr($error, 0, 200)]);

            return;
        }

        // `detail` is what the provider said, kept next to the code for the host (only ever Zoom's own short message).
        self::record($booking, ['status' => $final ? 'failed' : 'pending', 'error' => mb_substr($error, 0, 200), 'detail' => $detail === null ? null : mb_substr($detail, 0, 200)]);
    }

    /** Hint for the event type form: what the chosen provider still needs. */
    public static function hint(string $provider, ?Host $host = null): ?string
    {
        return match (self::problem($provider, $host)) {
            'zoom_not_configured' => __('statamic-booking::cp.conference_zoom_missing'),
            'no_google_target' => __('statamic-booking::cp.conference_meet_missing'),
            'no_microsoft_target' => __('statamic-booking::cp.conference_teams_missing'),
            default => null,
        };
    }

    private static function sendLinkMail(Booking $booking): void
    {
        if ($booking->email === null || $booking->scheduled_at === null || $booking->scheduled_at->isPast() || self::wants($booking) === null) {
            return;
        }

        self::mail($booking, function () use ($booking): void {
            app(BookingMailer::class)->queue($booking, (string) $booking->email, new MeetingLinkMail($booking, $booking->eventType ?? new EventType, self::hostEmail()));
        });
    }

    private static function sendFailedMail(Booking $booking): void
    {
        $host = self::hostEmail();
        if ($host === null) {
            return;
        }

        self::mail($booking, function () use ($booking, $host): void {
            app(BookingMailer::class)->queue($booking, $host, new ConferenceFailedMail($booking, $booking->eventType ?? new EventType));
        });
    }

    private static function mail(Booking $booking, Closure $send): void
    {
        try {
            $brandId = $booking->meta['brand_id'] ?? null;
            if (is_int($brandId) && BrandContext::multiBrandEnabled()) {
                BrandContext::runFor($brandId, $send);

                return;
            }

            $send();
        } catch (Throwable $e) {
            // The booking stands whatever happens to the mail.
            report($e);
        }
    }

    private static function hostEmail(): ?string
    {
        $email = trim((string) config('statamic-booking.native.host_email'));
        if ($email === '') {
            Log::warning('statamic-booking: native.host_email is empty, the host was not told about a video meeting.');
        }

        return $email === '' ? null : $email;
    }
}

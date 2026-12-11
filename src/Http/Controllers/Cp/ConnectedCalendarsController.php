<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Goldnead\StatamicBooking\Native\CalDav\CalDavHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Google\GoogleHealth;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftClient;
use Goldnead\StatamicBooking\Native\Microsoft\MicrosoftHealth;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Statamic\Http\Controllers\CP\CpController;

/**
 * All connected calendars on one screen, in the order a host thinks in: where do bookings go, and which calendars
 * keep a time free. The screen only reads and arranges. Saving goes through the update routes of the three provider
 * screens, which already carry every rule (what a calendar may do, which host it belongs to, what is read again).
 */
class ConnectedCalendarsController extends CpController
{
    private const PROVIDERS = [
        'google' => GoogleController::class,
        'microsoft' => MicrosoftController::class,
        'caldav' => CalDavController::class,
    ];

    public function index()
    {
        $this->authorize('manage booking setup');

        $title = __('statamic-booking::cp.connected');
        if ($setup = Setup::guard(
            $title,
            (new GoogleConnection)->getTable(), (new GoogleCalendarEntry)->getTable(), (new GoogleEvent)->getTable(),
            (new MicrosoftConnection)->getTable(), (new MicrosoftCalendarEntry)->getTable(), (new MicrosoftEvent)->getTable(),
            (new CalDavConnection)->getTable(), (new CalDavCalendarEntry)->getTable(), (new CalDavEvent)->getTable(),
        )) {
            return $setup;
        }

        $defaultHostId = Host::default()->id;
        $accounts = [];

        foreach (GoogleConnection::accounts()->load('calendars') as $account) {
            $accounts[] = $this->account('google', $account, $defaultHostId, [
                'name' => $account->email,
                'canRead' => $account->grants(GoogleClient::SCOPE_FREEBUSY),
                'canWrite' => $account->grants(GoogleClient::SCOPE_EVENTS),
            ], fn ($entry) => GoogleHealth::reason($entry));
        }
        foreach (MicrosoftConnection::accounts()->load('calendars') as $account) {
            $accounts[] = $this->account('microsoft', $account, $defaultHostId, [
                'name' => $account->email,
                'canRead' => $account->canRead(),
                'canWrite' => $account->canWrite(),
            ], fn ($entry) => MicrosoftHealth::reason($entry));
        }
        foreach (CalDavConnection::accounts()->load('calendars') as $account) {
            $accounts[] = $this->account('caldav', $account, $defaultHostId, [
                'name' => $account->displayName(),
                'canRead' => true,
                'canWrite' => true,
            ], fn ($entry) => CalDavHealth::reason($entry));
        }

        $google = app(GoogleClient::class);
        $microsoft = app(MicrosoftClient::class);

        return Inertia::render('statamic-booking::Connected/Index', [
            'title' => $title,
            'hosts' => Host::choices(),
            'accounts' => $accounts,
            'providers' => [
                // An unconfigured provider cannot start a login: its own screen says what is missing.
                ['key' => 'google', 'label' => __('statamic-booking::cp.google'), 'url' => $google->configured() ? cp_route('booking.google.connect', ['return' => 'connected']) : cp_route('booking.google.index')],
                ['key' => 'microsoft', 'label' => __('statamic-booking::cp.microsoft'), 'url' => $microsoft->configured() ? cp_route('booking.microsoft.connect', ['return' => 'connected']) : cp_route('booking.microsoft.index')],
                ['key' => 'caldav', 'label' => __('statamic-booking::cp.caldav'), 'url' => cp_route('booking.caldav.index')],
            ],
            'updateUrls' => [
                'google' => cp_route('booking.google.update'),
                'microsoft' => cp_route('booking.microsoft.update'),
                'caldav' => cp_route('booking.caldav.update'),
            ],
        ]);
    }

    /**
     * Disconnect an account with the provider screen's own routine, then stay on this screen. The routine's message is
     * already in the session when it returns its redirect, which is the only part dropped here.
     */
    public function disconnect(string $provider, int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_unless(isset(self::PROVIDERS[$provider]), 404);

        app(self::PROVIDERS[$provider])->disconnect($account);

        return redirect(cp_route('booking.connected.index'));
    }

    /**
     * @param  array{name: string|null, canRead: bool, canWrite: bool}  $account
     * @return array<string, mixed>
     */
    private function account(string $provider, object $connection, int $defaultHostId, array $account, callable $health): array
    {
        return $account + [
            'provider' => $provider,
            'providerLabel' => __('statamic-booking::cp.'.$provider),
            'id' => $connection->id,
            'hostId' => $connection->host_id ?? $defaultHostId,
            'status' => $connection->status,
            'lastError' => $connection->last_error,
            'writeError' => $connection->write_error,
            'urls' => [
                'refresh' => cp_route("booking.$provider.calendars.refresh", $connection->id),
                'disconnect' => cp_route('booking.connected.disconnect', ['provider' => $provider, 'account' => $connection->id]),
            ],
            'calendars' => $connection->calendars->map(function ($entry) use ($connection, $health) {
                $entry->setRelation('account', $connection);

                return [
                    'id' => $entry->id,
                    'summary' => $entry->label(),
                    'primary' => (bool) ($entry->is_primary ?? false),
                    'writable' => (bool) $entry->writable,
                    'readBusy' => (bool) $entry->read_busy,
                    'isTarget' => (bool) $entry->is_target,
                    'healthReason' => $health($entry),
                    'lastError' => $entry->last_error,
                ];
            })->values()->all(),
        ];
    }
}

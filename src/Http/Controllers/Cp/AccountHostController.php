<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\Schedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Which host a connected calendar account belongs to. One small endpoint for the three provider pages: the account
 * keeps its calendars and ticks, only `host_id` moves.
 */
class AccountHostController extends CpController
{
    private const MODELS = [
        'google' => GoogleConnection::class,
        'microsoft' => MicrosoftConnection::class,
        'caldav' => CalDavConnection::class,
    ];

    public function update(Request $request, string $provider, int $account): RedirectResponse
    {
        $this->authorize('manage booking setup');
        abort_unless(isset(self::MODELS[$provider]), 404);

        $values = $request->validate([
            'host_id' => ['required', 'integer', Rule::exists((new Host)->getTable(), 'id')],
        ]);

        $connection = self::MODELS[$provider]::query()->findOrFail($account);

        Schedule::ensureLockRow();
        DB::transaction(function () use ($connection, $values): void {
            // The lock deleting a host takes, and the host is looked at again under it.
            Schedule::lockCurrent();
            if (! Host::query()->whereKey((int) $values['host_id'])->exists()) {
                throw ValidationException::withMessages(['host_id' => __('statamic-booking::cp.host_gone')]);
            }

            $connection->forceFill(['host_id' => (int) $values['host_id']])->save();
        });

        return back()->with('success', __('statamic-booking::cp.account_host_saved'));
    }
}

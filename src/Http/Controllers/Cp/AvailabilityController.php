<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Statamic\CP\PublishForm;
use Statamic\Fields\Blueprint;
use Statamic\Http\Controllers\CP\CpController;

class AvailabilityController extends CpController
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** The host the screen is about: `?host=<id>` (or the form field `host`), else the site's default host. */
    private function host(Request $request): Host
    {
        $id = $request->input('host');

        return $id === null || $id === '' ? Host::default() : Host::query()->findOrFail((int) $id);
    }

    public function index(Request $request)
    {
        $title = __('statamic-booking::cp.availability');
        if ($setup = Setup::guard($title, (new Schedule)->getTable(), (new Override)->getTable(), (new Block)->getTable(), (new Host)->getTable())) {
            return $setup;
        }

        $host = $this->host($request);
        $defaultHostId = Host::default()->id;
        $schedule = Schedule::forHost($host);
        $now = CarbonImmutable::now($schedule->timezone);
        $weekly = [];
        foreach (self::DAYS as $day) {
            $ranges = $schedule->weekly[$day] ?? [];
            sort($ranges);
            foreach ($ranges as [$from, $to]) {
                $weekly[] = compact('day', 'from', 'to');
            }
        }

        $overrides = [];
        foreach (Override::query()->forHost($host, $defaultHostId)->where('date', '>=', $now->toDateString())->orderBy('date')->get() as $override) {
            $date = $override->date->toDateString();
            $note = $override->getAttribute('note');
            foreach ($override->ranges ?: [[null, null]] as [$from, $to]) {
                $overrides[] = compact('date', 'note', 'from', 'to') + ['whole_day_blocked' => $from === null];
            }
        }

        $blocks = Block::query()->forHost($host, $defaultHostId)->where('ends_at', '>', UtcDateTime::format($now))->orderBy('starts_at')->get()
            ->map(fn (Block $block) => [
                'from' => $block->starts_at->toIso8601String(),
                'to' => $block->ends_at->toIso8601String(),
                'note' => $block->getAttribute('note'),
            ])->all();

        $feedUrl = route('statamic-booking.feed', $schedule->ensureFeedToken());

        return PublishForm::make($this->blueprint($feedUrl, $host))->asConfig()->title($title)->submittingTo(cp_route('booking.availability', ['host' => $host->id]))
            ->values(['timezone' => $schedule->timezone] + compact('weekly', 'overrides', 'blocks'));
    }

    /** JSON for a script, a redirect back to the screen for the Inertia page (which then shows the new address). */
    public function regenerateFeed(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorize('manage booking setup');

        $token = Schedule::forHost($this->host($request))->regenerateFeedToken();

        return $request->expectsJson()
            ? response()->json(['url' => route('statamic-booking.feed', $token)], 200, ['Cache-Control' => 'no-store'])
            : back()->with('success', __('statamic-booking::cp.subscription_regenerated'));
    }

    public function update(Request $request): array
    {
        $this->authorize('manage booking setup');

        // Before the publish form: its date rule throws a TypeError on a value
        // that is not a string, which is a 500 for what is only bad input.
        $request->validate([
            'blocks' => ['nullable', 'array'],
            'blocks.*.from' => ['required', 'string', 'date'],
            'blocks.*.to' => ['required', 'string', 'date'],
        ]);

        $input = $request->only('timezone', 'weekly', 'overrides', 'blocks');
        foreach ((array) ($input['overrides'] ?? []) as $index => $row) {
            if (is_array($row) && in_array($row['whole_day_blocked'] ?? false, [true, 1, '1'], true)) {
                unset($input['overrides'][$index]['from'], $input['overrides'][$index]['to']);
            }
        }

        $values = PublishForm::make($this->blueprint())->submit($input);
        $weekly = [];
        foreach ($values['weekly'] ?? [] as $index => $row) {
            $weekly[$row['day']][] = $this->range($row, "weekly.$index");
        }

        $overrides = [];
        foreach ($values['overrides'] ?? [] as $index => $row) {
            $date = $row['date'];
            $note = $row['note'] ?? null;
            $range = ($row['whole_day_blocked'] ?? false) ? [] : $this->range($row, "overrides.$index");
            if (isset($overrides[$date]) && ($overrides[$date]['ranges'] === [] || $range === [] || $overrides[$date]['note'] !== $note)) {
                throw ValidationException::withMessages(["overrides.$index.date" => __('statamic-booking::cp.override_conflict')]);
            }

            $overrides[$date] ??= ['date' => $date, 'ranges' => [], 'note' => $note];
            if ($range !== []) {
                $overrides[$date]['ranges'][] = $range;
            }
        }

        $blocks = [];
        foreach ($values['blocks'] ?? [] as $index => $row) {
            // Both values passed `date` above, so what is left is `to` after `from`.
            $start = CarbonImmutable::parse($row['from']);
            $end = CarbonImmutable::parse($row['to']);
            if ($end <= $start) {
                throw ValidationException::withMessages(["blocks.$index.to" => __('statamic-booking::cp.end_after_start')]);
            }
            $blocks[] = ['starts_at' => $start, 'ends_at' => $end, 'note' => $row['note'] ?? null];
        }

        $host = $this->host($request);
        $defaultHostId = Host::default()->id;
        Schedule::ensureLockRow();
        Schedule::forHost($host);
        DB::transaction(function () use ($values, $weekly, $overrides, $blocks, $host, $defaultHostId): void {
            Schedule::lockCurrent();
            $schedule = Schedule::forHost($host);
            $now = CarbonImmutable::now($schedule->timezone);
            $today = $now->toDateString();
            foreach ($overrides as $date => $override) {
                if ($date < $today) {
                    throw ValidationException::withMessages(['overrides' => __('statamic-booking::cp.past_override')]);
                }
            }

            $schedule->update(['timezone' => $values['timezone'], 'weekly' => $weekly]);
            Override::query()->forHost($host, $defaultHostId)->where('date', '>=', $today)->delete();
            Block::query()->forHost($host, $defaultHostId)->where('ends_at', '>', UtcDateTime::format($now))->delete();
            foreach ($overrides as $override) {
                Override::query()->create($override + ['host_id' => $host->id]);
            }
            foreach ($blocks as $block) {
                if ($block['ends_at'] > $now) {
                    Block::query()->create($block + ['host_id' => $host->id]);
                }
            }
        });

        return [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{string, string}
     */
    private function range(array $row, string $path): array
    {
        if (! isset($row['from'], $row['to']) || $row['to'] <= $row['from']) {
            throw ValidationException::withMessages(["$path.to" => __('statamic-booking::cp.end_after_start')]);
        }

        return [$row['from'], $row['to']];
    }

    private function blueprint(?string $feedUrl = null, ?Host $host = null): Blueprint
    {
        $zones = DateTimeZone::listIdentifiers(DateTimeZone::ALL);
        $grid = ['mode' => 'table', 'width' => 100, 'full_width_setting' => true];
        $time = ['validate' => ['nullable', 'date_format:H:i']];
        $note = SetupBlueprint::field('note', 'text', ['validate' => ['nullable', 'string', 'max:255']]);
        $datetime = ['time_enabled' => true, 'time_seconds_enabled' => true, 'format' => 'Y-m-d\TH:i:sP', 'validate' => ['required']];

        // The screen is about one host at a time; with more than one the person picks whose hours these are.
        $switcher = $host !== null && Host::query()->count() > 1 ? [
            SetupBlueprint::field('host_switcher', 'host_switcher', [
                'options' => Host::choices(),
                'selected' => $host->id,
                'url' => cp_route('booking.availability'),
            ]),
        ] : [];

        return SetupBlueprint::make([
            'availability' => [
                ...$switcher,
                SetupBlueprint::field('timezone', 'select', ['options' => array_combine($zones, $zones), 'validate' => ['required', 'timezone:all']]),
                SetupBlueprint::field('weekly', 'grid', $grid + ['fields' => [
                    // Seven fixed days need no search. An open searchable select shows its search input, and that input's own width
                    // widened the column and pushed the neighbouring ones.
                    SetupBlueprint::field('day', 'select', ['searchable' => false, 'options' => SetupBlueprint::options(self::DAYS), 'validate' => ['required', 'in:'.implode(',', self::DAYS)]]),
                    SetupBlueprint::field('from', 'time', $time),
                    SetupBlueprint::field('to', 'time', $time),
                ]]),
            ],
            'exceptions' => [
                SetupBlueprint::field('overrides', 'grid', $grid + ['instructions' => __('statamic-booking::cp.override_hours_help'), 'fields' => [
                    SetupBlueprint::field('date', 'date', ['format' => 'Y-m-d', 'validate' => ['required']]),
                    SetupBlueprint::field('whole_day_blocked', 'toggle', ['validate' => ['boolean']]),
                    SetupBlueprint::field('from', 'time', $time + ['if' => ['whole_day_blocked' => false]]),
                    SetupBlueprint::field('to', 'time', $time + ['if' => ['whole_day_blocked' => false]]),
                    $note,
                ]]),
                SetupBlueprint::field('blocks', 'grid', $grid + ['fields' => [
                    SetupBlueprint::field('from', 'date', $datetime),
                    SetupBlueprint::field('to', 'date', $datetime),
                    $note,
                ]]),
            ],
        ] + ($feedUrl === null ? [] : ['subscription_calendar' => [
            SetupBlueprint::field('subscription_url', 'calendar_subscription', [
                'url' => $feedUrl,
                'regenerate_url' => cp_route('booking.feed.regenerate', $host === null ? [] : ['host' => $host->id]),
            ]),
        ]]));
    }
}

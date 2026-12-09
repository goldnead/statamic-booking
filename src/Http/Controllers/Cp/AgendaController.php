<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Casts\UtcDateTime;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Http\Controllers\CP\CpController;

class AgendaController extends CpController
{
    public function index(Request $request): Response
    {
        if ($setup = $this->setup()) {
            return $setup;
        }

        $timezone = Host::siteTimezone();
        $date = Validator::make($request->query(), ['date' => 'required|date_format:Y-m-d']);

        return Inertia::render('statamic-booking::Agenda/Index', [
            'agendaUrl' => cp_route('booking.agenda'),
            'eventsUrl' => cp_route('booking.agenda.events'),
            'bookingUrl' => cp_route('booking.agenda.booking', ['booking' => 'BOOKING_ID']),
            'timezone' => $timezone,
            'view' => $request->query('view') === 'month' ? 'month' : 'week',
            'date' => $date->passes() ? $date->validated()['date'] : CarbonImmutable::now($timezone)->toDateString(),
            'cancelled' => $request->query('cancelled') === '1',
            'statuses' => Booking::statuses(),
            'locale' => str_replace('_', '-', app()->getLocale()),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $range = Validator::make($request->query(), [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'cancelled' => 'sometimes|boolean',
        ])->validate();

        if (CarbonImmutable::parse($range['from'], 'UTC')->addDays(41)->toDateString() < $range['to']) {
            throw ValidationException::withMessages(['to' => __('statamic-booking::cp.agenda.range_error')]);
        }

        if ($this->setup()) {
            return $this->unavailable();
        }

        // `?host=<id>` shows one host's appointments, blocks and hours; without it the list shows every host's
        // appointments next to the hours of the default host.
        $filtered = $request->filled('host');
        $host = $filtered ? Host::query()->findOrFail((int) $request->query('host')) : Host::default();
        $schedule = Schedule::forHost($host);
        $zone = $schedule->timezone;
        $first = CarbonImmutable::parse($range['from'], $zone);
        $after = CarbonImmutable::parse($range['to'], $zone)->addDay()->startOfDay();
        $from = UtcDateTime::format($first);
        $to = UtcDateTime::format($after);

        $query = Booking::query()->where('scheduled_at', '<', $to)->when($filtered, fn ($query) => $query->forHost($host));
        if (! $request->boolean('cancelled')) {
            // What the slot finder treats as free again stays out of the way as well.
            $query->whereNotIn('status', [Booking::STATUS_CANCELLED, Booking::STATUS_REJECTED, Booking::STATUS_EXPIRED])
                ->where(fn ($query) => $query->where('status', '!=', Booking::STATUS_HELD)
                    ->orWhere('hold_expires_at', '>', UtcDateTime::format(CarbonImmutable::now('UTC'))));
        }

        // Bound the query even for bookings that started on an earlier day.
        // The exact overlap check stays in PHP so either database can run it.
        $longest = (int) Booking::query()->max('duration_minutes');
        $bookings = $query->where('scheduled_at', '>=', UtcDateTime::format($first->utc()->subMinutes($longest)))
            ->with('eventType')->orderBy('scheduled_at')->orderBy('id')->get()
            ->filter(fn (Booking $booking) => $booking->scheduled_at >= $first || $this->bookingEnd($booking) > $first)
            ->map(fn (Booking $booking) => $this->event($booking, $zone))->values();

        $blocks = Block::query()->when($filtered, fn ($query) => $query->forHost($host))->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->orderBy('starts_at')->get()->map(fn (Block $block) => [
                'id' => $block->getKey(),
                'start' => $block->starts_at->setTimezone($zone)->toIso8601String(),
                'end' => $block->ends_at->setTimezone($zone)->toIso8601String(),
                'note' => $block->getAttribute('note'),
            ]);

        $overrides = Override::query()->forHost($host)->whereBetween('date', [$range['from'], $range['to']])->orderBy('date')
            ->get()->keyBy(fn (Override $override) => $override->date->toDateString());
        $exceptions = [];
        $windows = [];

        for ($day = $first; $day < $after; $day = $day->addDay()->startOfDay()) {
            $date = $day->toDateString();
            $override = $overrides->get($date);
            $ranges = $override->ranges ?? $schedule->weekly[strtolower($day->format('D'))] ?? [];
            $windows[$date] = array_map(fn (array $range) => [
                'start' => CarbonImmutable::parse($date.' '.$range[0], $zone)->toIso8601String(),
                'end' => CarbonImmutable::parse($date.' '.$range[1], $zone)->toIso8601String(),
            ], $ranges);

            if ($override) {
                $exceptions[] = [
                    'date' => $date,
                    'start' => $day->toIso8601String(),
                    'end' => $day->addDay()->startOfDay()->toIso8601String(),
                    'closed' => $ranges === [],
                    'note' => $override->getAttribute('note'),
                    'ranges' => $windows[$date],
                ];
            }
        }

        return response()->json(['bookings' => $bookings, 'blocks' => $blocks, 'overrides' => $exceptions, 'windows' => $windows]);
    }

    public function booking(string $booking): JsonResponse
    {
        if ($this->setup()) {
            return $this->unavailable();
        }

        $record = Booking::query()->with('eventType')->findOrFail($booking);
        $answers = $record->meta['answers'] ?? [];
        $type = $record->snapshot();

        return response()->json($this->event($record, Host::siteTimezone()) + [
            'email' => $record->email,
            'timezone' => $record->timezone,
            'duration_minutes' => $record->duration_minutes,
            'answers' => is_array($answers) ? array_filter($answers, 'is_scalar') : [],
            'labelled_answers' => TypeSnapshot::answers($record),
            // The join link belongs to the single booking only, never to the list (`event()` is shared by both).
            'meeting_url' => $record->meeting_url,
            'location' => Conference::location($record, $type),
            'conference_note' => $this->conferenceNote($record),
            'price_cents' => $type?->price_cents,
            'currency' => $type?->currency,
            'listing_url' => cp_route('utilities.bookings', ['search' => $record->external_id]),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** What the host should know about the video meeting of a booking, or null when there is nothing to say. */
    private function conferenceNote(Booking $booking): ?string
    {
        if (Conference::wants($booking) === null) {
            return null;
        }

        $state = Conference::state($booking);
        $error = (string) ($state['error'] ?? '');
        $status = $state['status'] ?? 'pending';

        return match (true) {
            $status === 'failed' => __('statamic-booking::cp.agenda_conference_failed', ['error' => $error]),
            $error !== '' => __('statamic-booking::cp.agenda_conference_update_failed', ['error' => $error]),
            $status === 'pending' || blank($booking->meeting_url) => __('statamic-booking::cp.agenda_conference_pending'),
            default => null,
        };
    }

    private function setup(): ?Response
    {
        return Setup::guard(
            __('statamic-booking::cp.agenda.title'),
            Booking::tableName(),
            (new EventType)->getTable(),
            (new Schedule)->getTable(),
            (new Override)->getTable(),
            (new Block)->getTable(),
        );
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['message' => __('statamic-booking::messages.setup_required_description')], 503);
    }

    private function bookingEnd(Booking $booking): ?CarbonImmutable
    {
        return $booking->scheduled_at?->utc()->addMinutes(max(0, $booking->duration_minutes ?? 0));
    }

    /** @return array<string, mixed> */
    private function event(Booking $booking, string $zone): array
    {
        return [
            'id' => $booking->id,
            'external_id' => $booking->external_id,
            'name' => $booking->name,
            'status' => $booking->status,
            'start' => $booking->scheduled_at?->setTimezone($zone)->toIso8601String(),
            'end' => $this->bookingEnd($booking)?->setTimezone($zone)->toIso8601String(),
            'event_type' => $booking->snapshot()->title ?? $booking->meta['title'] ?? null,
            'endpoint' => $booking->endpoint,
        ];
    }
}

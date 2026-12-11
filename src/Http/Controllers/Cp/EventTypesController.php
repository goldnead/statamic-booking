<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Conference\Conference;
use Goldnead\StatamicBooking\Support\BookingRedirect;
use Goldnead\StatamicBooking\Support\Language;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Statamic\CP\PublishForm;
use Statamic\Facades\Entry;
use Statamic\Fields\Blueprint;
use Throwable;

class EventTypesController extends SetupListingController
{
    /** @var list<string> */
    public const RESERVED_HANDLES = ['embed', 'once', 'manage', 'booked', 'assets', 'feed', 'slots', 'days'];

    /** What the coaching mode select shows for "no coaching" (the column holds null). */
    private const COACHING_OFF = 'off';

    /** A new type reminds the guest a day before. An existing type with no value keeps none. */
    private const DEFAULT_REMINDER_MINUTES = 1440;

    protected const PAGE = 'event-types';

    protected const LEAD = 'title';

    protected const COLUMNS = [
        'title' => 'title',
        'kind' => 'kind',
        'duration_minutes' => 'duration_minutes',
        'price' => 'price_cents',
        'requires_confirmation' => 'requires_confirmation',
        'active' => 'active',
    ];

    protected function model(): EventType
    {
        return new EventType;
    }

    /** @param EventType $record */
    protected function row(Model $record): array
    {
        return [
            'id' => $record->id,
            'title' => $record->title,
            'kind' => __('statamic-booking::cp.option_'.($record->kind ?: EventType::KIND_SINGLE)),
            'duration_minutes' => $record->duration_minutes,
            'price' => $record->price_cents === null ? null : $record->price_cents / 100,
            'currency' => $record->getAttribute('currency'),
            'requires_confirmation' => $record->requires_confirmation,
            'active' => $record->active,
            'snippet' => '{{ booking:picker type="'.$record->handle.'" }}',
            // data-view: "calendar" (default) or "list".
            'embed_snippet' => '<div data-statamic-booking="'.$record->handle.'" data-view="calendar"></div> '
                .'<script defer src="'.PickerAssetController::url('embed.js').'"></script>',
            'edit_url' => cp_route('booking.event-types.edit', $record->id),
        ];
    }

    public function index(Request $request)
    {
        return $this->setup() ?? parent::index($request);
    }

    public function create(): PublishForm|Response
    {
        return $this->setup() ?? $this->form(new EventType, __('statamic-booking::cp.create_event-types'))
            ->submittingTo(cp_route('booking.event-types.store'), 'POST');
    }

    public function edit(EventType $record): PublishForm|Response
    {
        return $this->setup() ?? $this->form($record, $record->title)
            ->submittingTo(cp_route('booking.event-types.update', $record->id));
    }

    public function store(Request $request): array|Response
    {
        return $this->update($request, new EventType);
    }

    public function update(Request $request, EventType $record): array|Response
    {
        $this->authorize('manage booking setup');
        if ($setup = $this->setup()) {
            return $setup;
        }

        $blueprint = $this->blueprint($record);
        $values = PublishForm::make($blueprint)->submit($request->only($blueprint->fields()->all()->keys()->all()));
        // Diese Handles kollidieren mit festen Pfaden unter /native/ (embed/<handle>, once, manage, ...).
        Validator::make(
            ['handle' => $values['handle'] ?? null],
            ['handle' => ['not_in:'.implode(',', self::RESERVED_HANDLES)]],
            ['handle.not_in' => __('statamic-booking::cp.handle_reserved', ['handles' => implode(', ', self::RESERVED_HANDLES)])],
        )->validate();
        // Blueprint rules are plain strings and cannot depend on a sibling field, so the link check lives here.
        if (($values['location_type'] ?? null) === 'link' && filled($values['location_value'] ?? null)) {
            Validator::make(
                ['location_value' => $values['location_value']],
                ['location_value' => ['url:http,https']],
                [],
                ['location_value' => __('statamic-booking::cp.location_value')],
            )->validate();
        }

        $redirect = $values['redirect_url'] ?? null;
        if (filled($redirect)) {
            if (str_starts_with($redirect, 'entry::')) {
                if (Entry::find(substr($redirect, strlen('entry::'))) === null) {
                    throw ValidationException::withMessages(['redirect_url' => __('statamic-booking::cp.redirect_entry_missing')]);
                }
            } elseif (! BookingRedirect::isRelativePath($redirect)) {
                Validator::make(
                    ['redirect_url' => $redirect],
                    ['redirect_url' => ['url:http,https']],
                    [],
                    ['redirect_url' => __('statamic-booking::cp.redirect_url')],
                )->validate();
            }
        }
        $values['redirect_url'] = filled($redirect) ? $redirect : null;

        if (array_key_exists('coaching_mode', $values)) {
            $values['coaching_mode'] = in_array($values['coaching_mode'], [EventType::COACHING_TRACK, EventType::COACHING_CREDIT], true) ? $values['coaching_mode'] : null;
            // The type select is hidden while coaching is off: what stays in it from before must not bind the type to coaching.
            if ($request->input('coaching_mode') === self::COACHING_OFF && array_key_exists('coaching_session_type_id', $values)) {
                $values['coaching_session_type_id'] = null;
            }
        }

        $values['language'] = ($values['language'] ?? null) ?: null;
        $values['conference_provider'] = ($values['conference_provider'] ?? null) ?: Conference::NONE;
        if ($values['conference_provider'] === Conference::LINK && ! (($values['location_type'] ?? null) === 'link' && filled($values['location_value'] ?? null))) {
            throw ValidationException::withMessages(['conference_provider' => __('statamic-booking::cp.conference_link_needs_value')]);
        }

        $participants = $this->applyKind($values, $record);

        $price = Arr::pull($values, 'price');
        $values['price_cents'] = $price === null || $price === '' ? null : (int) round((float) $price * 100);
        $durations = array_values(Arr::pull($values, 'durations') ?? []);
        if ($durations) {
            $paid = filled($durations[0]['price'] ?? null);
            $messages = [];
            if (count($durations) < 2) {
                $messages['durations'] = __('statamic-booking::cp.durations_minimum');
            }
            if (Arr::get($values, 'coaching_session_type_id', $record->coaching_session_type_id) !== null) {
                $messages['durations'] = __('statamic-booking::cp.durations_coaching');
            }
            $minutes = [];
            foreach ($durations as $index => $duration) {
                $length = (int) $duration['minutes'];
                if (isset($minutes[$length])) {
                    $messages["durations.$index.minutes"] = __('statamic-booking::cp.durations_distinct');
                }
                $minutes[$length] = true;
                $price = $duration['price'] ?? null;
                $cents = filled($price) ? (int) round((float) $price * 100) : null;
                if (($cents !== null) !== $paid || ($cents === null && $values['price_cents'] !== null)) {
                    $messages["durations.$index.price"] = __('statamic-booking::cp.durations_pricing');
                }
                $durations[$index] = ['minutes' => $length, 'price_cents' => $cents, 'label' => $duration['label'] ?? null];
            }
            if ($messages !== []) {
                throw ValidationException::withMessages($messages);
            }
            $values['duration_minutes'] = $durations[0]['minutes'];
            $values['price_cents'] = $durations[0]['price_cents'];
        }
        $values['durations'] = $durations ?: null;
        if (isset($values['questions'])) {
            $values['questions'] = array_values(array_map(fn ($row) => Arr::only($row, ['handle', 'label', 'type', 'required', 'options']), $values['questions']));
            Validator::make($values, [
                'questions.*.handle' => ['distinct'],
                'questions.*.options' => ['required_if:questions.*.type,select,radio', 'nullable', 'array'],
                'questions.*.options.*' => ['required', 'string', 'max:255'],
            ])->validate();
        }

        Schedule::ensureLockRow();
        DB::transaction(function () use ($record, $values, $participants): void {
            // The lock deleting a host takes: a host cannot go between the check above and this save.
            Schedule::lockCurrent();
            $named = array_filter([$values['host_id'] ?? null, ...array_keys($participants)]);
            if ($named !== [] && Host::query()->whereIn('id', array_unique($named))->count() !== count(array_unique($named))) {
                throw ValidationException::withMessages(['host_id' => __('statamic-booking::cp.host_gone')]);
            }

            $record->fill($values)->save();
            // Only a collective type has participants; any other kind drops the rows it may have kept.
            $record->hosts()->sync($participants);
        });

        return $this->saved();
    }

    /**
     * Sets what the kind decides and refuses what does not go with it. The server decides, not the form: a group
     * has seats and one host, never a coaching link, a video provider with an API or several durations; a collective
     * type has at least two participants (one of them required) and no coaching either; the kind of a type with
     * bookings stays as it is.
     *
     * @param  array<string, mixed>  $values
     * @return array<int, array{required: bool}> The participants keyed by host id (empty unless collective).
     */
    private function applyKind(array &$values, EventType $record): array
    {
        $kind = ($values['kind'] ?? null) ?: ($record->kind ?: EventType::KIND_SINGLE);
        $capacity = Arr::pull($values, 'capacity');
        $rows = Arr::pull($values, 'participants') ?? [];
        $hostId = $values['host_id'] ?? null;
        $messages = [];

        if ($record->exists && $record->kind !== $kind && $record->bookings()->exists()) {
            $messages['kind'] = __('statamic-booking::cp.kind_has_bookings');
        }
        if ($kind !== EventType::KIND_SINGLE && Arr::get($values, 'coaching_session_type_id', $record->coaching_session_type_id) !== null) {
            $messages['coaching_session_type_id'] = __('statamic-booking::cp.kind_no_coaching');
        }

        if ($kind === EventType::KIND_GROUP) {
            if (! is_numeric($capacity) || (int) $capacity != $capacity || (int) $capacity < 2 || (int) $capacity > 500) {
                $messages['capacity'] = __('statamic-booking::cp.capacity_range');
            }
            if (in_array($values['conference_provider'] ?? null, Conference::API, true)) {
                $messages['conference_provider'] = __('statamic-booking::cp.group_no_conference');
            }
            if (filled($values['durations'] ?? null)) {
                $messages['durations'] = __('statamic-booking::cp.group_no_durations');
            }
        }

        $participants = [];
        if ($kind === EventType::KIND_COLLECTIVE) {
            // The same rule as for a group, for the same reason: one video meeting needs one calendar to make it, and the other
            // participants of a collective booking sit in other accounts (or have none) and would only get the link later.
            if (in_array($values['conference_provider'] ?? null, Conference::API, true)) {
                $messages['conference_provider'] = __('statamic-booking::cp.collective_no_conference');
            }
            foreach ((array) $rows as $row) {
                if (is_array($row) && filled($row['host'] ?? null)) {
                    $participants[(int) $row['host']] = ['required' => (bool) ($row['required'] ?? false)];
                }
            }
            if (count($participants) < 2) {
                $messages['participants'] = __('statamic-booking::cp.participants_minimum');
            } elseif (! in_array(true, array_column($participants, 'required'), true)) {
                $messages['participants'] = __('statamic-booking::cp.participants_required');
            }
            if (Host::query()->whereKey(array_keys($participants))->count() !== count($participants)) {
                $messages['participants'] = __('statamic-booking::cp.participants_unknown');
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }

        $values['kind'] = $kind;
        $values['capacity'] = $kind === EventType::KIND_GROUP ? (int) $capacity : null;
        $values['host_id'] = $kind === EventType::KIND_COLLECTIVE ? null : (filled($hostId) ? (int) $hostId : Host::default()->id);

        return $participants;
    }

    private function setup(): ?Response
    {
        $title = __('statamic-booking::cp.event-types');

        return Setup::guard($title, (new Host)->getTable(), Booking::tableName().'_event_type_hosts')
            ?? Setup::guardColumns($title, $this->model()->getTable(), 'durations', 'redirect_url', 'conference_provider', 'language', 'kind', 'capacity', 'host_id', 'mail_group');
    }

    /**
     * What the providers need, with a warning for each one that is not ready (the form saves anyway: bookings then run without a link).
     * Meet and Teams need the target calendar of the host the type is with, not of the default host.
     */
    private function conferenceInstructions(EventType $record): string
    {
        $host = $record->resolveHost();
        $warnings = array_filter(array_map(fn (string $provider) => Conference::hint($provider, $host), Conference::API));

        return trim(__('statamic-booking::cp.conference_instructions').' '.implode(' ', $warnings));
    }

    /**
     * The coaching types to pick from as key/value pairs, or null when the Coaching addon is not installed (or not set up).
     * The type the record already names stays listed even if it is no longer active or belongs to another brand.
     *
     * @return list<array{key: string, value: string}>|null
     */
    private function coachingTypes(EventType $record): ?array
    {
        $model = 'Goldnead\\Coaching\\Models\\CoachingSessionType';
        if (! class_exists($model)) {
            return null;
        }

        try {
            $types = $model::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($type) => ['key' => (string) $type->getKey(), 'value' => (string) $type->getAttribute('name')])->all();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $current = $record->getAttribute('coaching_session_type_id');
        if ($current !== null && ! in_array((string) $current, array_column($types, 'key'), true)) {
            $types[] = ['key' => (string) $current, 'value' => __('statamic-booking::cp.coaching_type_unknown', ['id' => $current])];
        }

        return $types;
    }

    private function form(EventType $record, string $title): PublishForm
    {
        $values = $record->attributesToArray();
        $values['price'] = $record->price_cents === null ? null : number_format($record->price_cents / 100, 2, '.', '');
        $values['durations'] = array_map(fn (array $duration) => [
            'minutes' => $duration['minutes'],
            'price' => $duration['price_cents'] === null ? null : number_format($duration['price_cents'] / 100, 2, '.', ''),
            'label' => $duration['label'],
        ], $record->durations ?? []);
        $values['host_id'] = (string) ($record->host_id ?? Host::default()->id);
        $values['coaching_mode'] = $record->getAttribute('coaching_mode') ?: self::COACHING_OFF;
        // A select holds its options' keys as text.
        $values['coaching_session_type_id'] = $record->getAttribute('coaching_session_type_id') === null ? null : (string) $record->getAttribute('coaching_session_type_id');
        if (! $record->exists) {
            $values['reminder_minutes_before'] = self::DEFAULT_REMINDER_MINUTES;
        }
        $values['participants'] = $record->exists ? $record->hosts()->get()->map(fn (Host $host) => [
            'host' => (string) $host->id,
            'required' => (bool) data_get($host, 'pivot.required'),
        ])->all() : [];

        return PublishForm::make($this->blueprint($record))->title($title)->icon(static::ICON)->values($values);
    }

    private function blueprint(EventType $record): Blueprint
    {
        $unique = Rule::unique($record->getTable(), 'handle');
        if ($record->exists) {
            $unique->ignore($record->getKey());
        }

        $locations = SetupBlueprint::options(['link', 'address', 'phone']);
        if ($record->exists && ! isset($locations[$record->location_type])) {
            $locations[$record->location_type] = $record->location_type;
        }

        $details = [
            SetupBlueprint::field('title', 'text', ['validate' => ['required', 'string', 'max:255']]),
            SetupBlueprint::field('handle', 'slug', [
                'from' => 'title',
                'validate' => ['required', 'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D', 'max:64', (string) $unique],
            ]),
            SetupBlueprint::field('description', 'textarea', ['validate' => ['nullable', 'string']]),
        ];

        // Who takes part comes right after the name: it decides which of the other settings make sense.
        $settings = [
            SetupBlueprint::field('location_type', 'select', ['options' => $locations, 'validate' => ['required', (string) Rule::in(array_keys($locations))]]),
            SetupBlueprint::field('location_value', 'text', ['validate' => ['nullable', 'string', 'max:255']]),
            SetupBlueprint::field('conference_provider', 'select', [
                'options' => SetupBlueprint::options(Conference::providers()),
                'default' => Conference::NONE,
                'instructions' => $this->conferenceInstructions($record),
                'validate' => ['nullable', (string) Rule::in(Conference::providers())],
            ]),
            SetupBlueprint::field('language', 'select', [
                'options' => Language::names(),
                'clearable' => true,
                'instructions' => __('statamic-booking::cp.language_instructions'),
                'validate' => ['nullable', (string) Rule::in(Language::available())],
            ]),
            SetupBlueprint::field('mail_group', 'text', [
                'instructions' => __('statamic-booking::cp.mail_group_instructions'),
                'validate' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/D'],
            ]),
            // The `link` fieldtype keeps a page of the site as `entry::<id>` and anything typed in as it was typed, so a stored
            // address stays what it was. That it is an address is checked in update(): a rule here cannot tell the two apart.
            SetupBlueprint::field('redirect_url', 'link', [
                'instructions' => __('statamic-booking::cp.redirect_url_instructions'),
                'validate' => ['nullable', 'string', 'max:2048'],
            ]),
            SetupBlueprint::field('price', 'text', ['input_type' => 'number', 'validate' => ['nullable', 'numeric', 'min:0', 'max:42949672.95', 'decimal:0,2']]),
            SetupBlueprint::field('currency', 'text', ['validate' => ['required', 'regex:/^[A-Z]{3}$/D']]),
            SetupBlueprint::field('requires_confirmation', 'toggle', [
                'instructions' => __('statamic-booking::cp.requires_confirmation_instructions'),
                'validate' => ['boolean'],
            ]),
            SetupBlueprint::field('active', 'toggle', [
                'instructions' => __('statamic-booking::cp.active_instructions'),
                'default' => true,
                'validate' => ['boolean'],
            ]),
        ];

        if (Schema::hasColumn($record->getTable(), 'coaching_mode')) {
            // "off" is what the column keeps as null: a select cannot hold an empty choice, and an empty one tells nobody what it does.
            $settings[] = SetupBlueprint::field('coaching_mode', 'select', [
                'options' => SetupBlueprint::options([self::COACHING_OFF, 'track', 'credit']),
                'default' => self::COACHING_OFF,
                'instructions' => __('statamic-booking::cp.coaching_mode_instructions'),
                'validate' => ['nullable', 'in:'.self::COACHING_OFF.',track,credit'],
            ]);
        }
        if (Schema::hasColumn($record->getTable(), 'coaching_session_type_id')) {
            $types = $this->coachingTypes($record);
            // Without the Coaching addon there is nothing to pick from. The field stays in the blueprint (a value saved by
            // other means keeps its rules and its server-side checks) and is only not shown.
            $settings[] = SetupBlueprint::field('coaching_session_type_id', $types === null ? 'integer' : 'select', [
                'validate' => ['nullable', 'integer', 'min:1'],
            ] + ($types === null ? ['visibility' => 'hidden'] : [
                'options' => $types,
                'clearable' => true,
                'placeholder' => __('statamic-booking::cp.coaching_type_any'),
                'instructions' => __('statamic-booking::cp.coaching_session_type_id_instructions'),
                'if' => ['coaching_mode' => 'not '.self::COACHING_OFF],
            ]));
        }

        $timing = [];
        foreach ([
            // handle => [required, min, max, the unit the column counts in, the units the editor can pick, whether it explains itself]
            // The limits count in the column's unit, whatever the editor picks. SlotFinder looks for existing bookings
            // at most 1440 minutes back (MAX_DURATION_MINUTES).
            'duration_minutes' => [true, 1, 1440, 'minutes', ['minutes']],
            'buffer_before_minutes' => [true, 0, 65535, 'minutes', ['minutes', 'hours']],
            'buffer_after_minutes' => [true, 0, 65535, 'minutes', ['minutes', 'hours']],
            'min_notice_minutes' => [true, 0, 4294967295, 'minutes', ['minutes', 'hours', 'days']],
            'max_days_ahead' => [true, 1, 65535, 'days', ['days', 'weeks']],
            'slot_interval_minutes' => [false, 1, 65535, 'minutes', ['minutes', 'hours']],
            'daily_limit' => [false, 1, 65535, null, []],
            'cancel_cutoff_hours' => [true, 0, 65535, 'hours', ['hours', 'days']],
            'reminder_minutes_before' => [false, 0, 4294967295, 'minutes', ['minutes', 'hours', 'days']],
        ] as $handle => [$required, $minimum, $maximum, $base, $units]) {
            $timing[] = SetupBlueprint::field($handle, $base === null ? 'integer' : 'duration_unit', [
                'width' => 50,
                'validate' => [$required ? 'required' : 'nullable', 'integer', "min:$minimum", "max:$maximum"],
            ] + ($base === null ? [] : ['base' => $base, 'units' => $units])
                + ['instructions' => __("statamic-booking::cp.{$handle}_instructions")]);
        }

        // key/value pairs, not a keyed array: numeric keys would be read as a list and show the id instead of the name.
        $hosts = array_map(fn (array $host) => ['key' => (string) $host['value'], 'value' => $host['label']], Host::choices());
        $hostRule = (string) Rule::exists((new Host)->getTable(), 'id');
        // The kind decides which of the three fields show; the server decides what is allowed (applyKind).
        $attendance = [
            SetupBlueprint::field('kind', 'select', [
                'options' => SetupBlueprint::options([EventType::KIND_SINGLE, EventType::KIND_GROUP, EventType::KIND_COLLECTIVE]),
                'default' => EventType::KIND_SINGLE,
                'instructions' => __('statamic-booking::cp.kind_instructions'),
                'validate' => ['nullable', 'in:single,group,collective'],
            ]),
            SetupBlueprint::field('capacity', 'integer', [
                'if' => ['kind' => 'group'],
                'instructions' => __('statamic-booking::cp.capacity_instructions'),
                'validate' => ['nullable', 'integer'],
            ]),
            SetupBlueprint::field('host_id', 'select', [
                'options' => $hosts,
                'if' => ['kind' => 'not collective'],
                'validate' => ['nullable', $hostRule],
            ]),
            SetupBlueprint::field('participants', 'grid', [
                'if' => ['kind' => 'collective'],
                'max_rows' => 20,
                'mode' => 'table',
                'instructions' => __('statamic-booking::cp.participants_instructions'),
                'fields' => [
                    ['handle' => 'host', 'field' => [
                        'display' => __('statamic-booking::cp.participant_host'),
                        'type' => 'select',
                        'options' => $hosts,
                        'validate' => ['required', $hostRule, 'distinct'],
                    ]],
                    ['handle' => 'required', 'field' => [
                        'display' => __('statamic-booking::cp.participant_required'),
                        'type' => 'toggle',
                        'validate' => ['boolean'],
                    ]],
                ],
            ]),
        ];

        return SetupBlueprint::make([
            'details' => $details,
            'attendance' => $attendance,
            'event_settings' => $settings,
            'timing' => $timing,
            'durations_section' => [
                SetupBlueprint::field('durations', 'grid', [
                    'max_rows' => 6,
                    'instructions' => __('statamic-booking::cp.durations_instructions'),
                    'fields' => [
                        SetupBlueprint::field('minutes', 'integer', ['validate' => ['required', 'integer', 'min:1', 'max:1440', 'distinct']]),
                        SetupBlueprint::field('price', 'text', ['input_type' => 'number', 'validate' => ['nullable', 'numeric', 'min:0', 'max:42949672.95', 'decimal:0,2']]),
                        SetupBlueprint::field('label', 'text', ['validate' => ['nullable', 'string', 'max:255']]),
                    ],
                ]),
            ],
            'questions' => [
                SetupBlueprint::field('questions', 'grid', ['mode' => 'stacked', 'max_rows' => 10, 'fields' => [
                    SetupBlueprint::field('handle', 'slug', ['from' => 'label', 'validate' => ['required', 'alpha_dash:ascii', 'distinct']]),
                    SetupBlueprint::field('label', 'text', ['validate' => ['required', 'string', 'max:255']]),
                    SetupBlueprint::field('type', 'select', ['options' => SetupBlueprint::options(['text', 'textarea', 'email', 'select', 'checkbox', 'phone', 'radio']), 'validate' => ['required', 'in:text,textarea,email,select,checkbox,phone,radio']]),
                    SetupBlueprint::field('required', 'toggle', ['instructions' => __('statamic-booking::cp.question_required_instructions')]),
                    SetupBlueprint::field('options', 'list'),
                ]]),
            ],
        ]);
    }
}

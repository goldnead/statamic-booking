<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Models\EventType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Statamic\CP\PublishForm;
use Statamic\Fields\Blueprint;

class EventTypesController extends SetupListingController
{
    /** @var list<string> */
    public const RESERVED_HANDLES = ['embed', 'once', 'manage', 'booked', 'assets', 'feed', 'slots', 'days'];

    protected const PAGE = 'event-types';

    protected const LEAD = 'title';

    protected const COLUMNS = [
        'title' => 'title',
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
            'duration_minutes' => $record->duration_minutes,
            'price' => $record->price_cents === null ? null : $record->price_cents / 100,
            'currency' => $record->getAttribute('currency'),
            'requires_confirmation' => $record->requires_confirmation,
            'active' => $record->active,
            'snippet' => '{{ booking:picker type="'.$record->handle.'" }}',
            'edit_url' => cp_route('booking.event-types.edit', $record->id),
        ];
    }

    public function create(): PublishForm
    {
        return $this->form(new EventType, __('statamic-booking::cp.create_event-types'))
            ->submittingTo(cp_route('booking.event-types.store'), 'POST');
    }

    public function edit(EventType $record): PublishForm
    {
        return $this->form($record, $record->title)
            ->submittingTo(cp_route('booking.event-types.update', $record->id));
    }

    public function store(Request $request): array
    {
        return $this->update($request, new EventType);
    }

    public function update(Request $request, EventType $record): array
    {
        $this->authorize('manage booking setup');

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

        $price = Arr::pull($values, 'price');
        $values['price_cents'] = $price === null || $price === '' ? null : (int) round((float) $price * 100);
        if (isset($values['questions'])) {
            $values['questions'] = array_values(array_map(fn ($row) => Arr::only($row, ['handle', 'label', 'type', 'required', 'options']), $values['questions']));
        }

        $record->fill($values)->save();

        return $this->saved();
    }

    private function form(EventType $record, string $title): PublishForm
    {
        $values = $record->attributesToArray();
        $values['price'] = $record->price_cents === null ? null : number_format($record->price_cents / 100, 2, '.', '');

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
            SetupBlueprint::field('location_type', 'select', ['options' => $locations, 'validate' => ['required', (string) Rule::in(array_keys($locations))]]),
            SetupBlueprint::field('location_value', 'text', ['validate' => ['nullable', 'string', 'max:255']]),
            SetupBlueprint::field('price', 'text', ['input_type' => 'number', 'validate' => ['nullable', 'numeric', 'min:0', 'max:42949672.95', 'decimal:0,2']]),
            SetupBlueprint::field('currency', 'text', ['validate' => ['required', 'regex:/^[A-Z]{3}$/D']]),
            SetupBlueprint::field('requires_confirmation', 'toggle', ['validate' => ['boolean']]),
            SetupBlueprint::field('active', 'toggle', ['validate' => ['boolean']]),
        ];

        if (Schema::hasColumn($record->getTable(), 'coaching_mode')) {
            $details[] = SetupBlueprint::field('coaching_mode', 'select', [
                'options' => SetupBlueprint::options(['track', 'credit']),
                'clearable' => true,
                'validate' => ['nullable', 'in:track,credit'],
            ]);
        }
        if (Schema::hasColumn($record->getTable(), 'coaching_session_type_id')) {
            $details[] = SetupBlueprint::field('coaching_session_type_id', 'integer', ['validate' => ['nullable', 'integer', 'min:1']]);
        }

        $timing = [];
        foreach ([
            // SlotFinder looks for existing bookings at most 1440 minutes back (MAX_DURATION_MINUTES).
            'duration_minutes' => [true, 1, 1440],
            'buffer_before_minutes' => [true, 0, 65535],
            'buffer_after_minutes' => [true, 0, 65535],
            'min_notice_minutes' => [true, 0, 4294967295],
            'max_days_ahead' => [true, 1, 65535],
            'slot_interval_minutes' => [false, 1, 65535],
            'daily_limit' => [false, 1, 65535],
            'cancel_cutoff_hours' => [true, 0, 65535],
            'reminder_minutes_before' => [false, 0, 4294967295],
        ] as $handle => [$required, $minimum, $maximum]) {
            $timing[] = SetupBlueprint::field($handle, 'integer', [
                'width' => 50,
                'validate' => [$required ? 'required' : 'nullable', 'integer', "min:$minimum", "max:$maximum"],
            ]);
        }

        return SetupBlueprint::make([
            'details' => $details,
            'timing' => $timing,
            'questions' => [
                SetupBlueprint::field('questions', 'grid', ['mode' => 'stacked', 'fields' => [
                    SetupBlueprint::field('handle', 'slug', ['from' => 'label', 'validate' => ['required', 'alpha_dash:ascii', 'distinct']]),
                    SetupBlueprint::field('label', 'text', ['validate' => ['required', 'string', 'max:255']]),
                    SetupBlueprint::field('type', 'select', ['options' => SetupBlueprint::options(['text', 'textarea', 'email', 'select', 'checkbox']), 'validate' => ['required', 'in:text,textarea,email,select,checkbox']]),
                    SetupBlueprint::field('required', 'toggle'),
                    SetupBlueprint::field('options', 'list'),
                ]]),
            ],
        ]);
    }
}

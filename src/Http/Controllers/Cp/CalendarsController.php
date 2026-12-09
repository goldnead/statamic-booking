<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Statamic\CP\PublishForm;
use Statamic\Fields\Blueprint;

class CalendarsController extends SetupListingController
{
    protected const PAGE = 'calendars';

    protected const LEAD = 'label';

    protected const COLUMNS = ['label' => 'label', 'active' => 'active', 'fetched_at' => 'fetched_at', 'error' => 'last_error'];

    protected function model(): Feed
    {
        return new Feed;
    }

    /** @param Feed $record */
    protected function row(Model $record): array
    {
        return [
            'id' => $record->id,
            'label' => $record->label,
            'active' => $record->active,
            'fetched_at' => $record->fetched_at?->toIso8601String(),
            'error' => $record->last_error !== null,
            'unhealthy_since' => FeedHealth::since($record)?->toIso8601String(),
            'edit_url' => cp_route('booking.calendars.edit', $record->id),
        ];
    }

    public function create(): PublishForm
    {
        return $this->form(new Feed, __('statamic-booking::cp.create_calendars'))
            ->submittingTo(cp_route('booking.calendars.store'), 'POST');
    }

    public function edit(Feed $record): PublishForm
    {
        return $this->form($record, $record->label)
            ->submittingTo(cp_route('booking.calendars.update', $record->id));
    }

    public function store(Request $request): array
    {
        return $this->update($request, new Feed);
    }

    public function update(Request $request, Feed $record): array
    {
        $this->authorize('manage booking setup');

        try {
            $values = PublishForm::make($this->blueprint($record))->submit($request->only('label', 'url', 'active'));
        } catch (ValidationException $exception) {
            // Laravel flashes old form input on HTML validation failures.
            $request->replace($request->except('url'));

            throw $exception;
        }
        if (blank($values['url'] ?? null) || ($record->exists && $record->url === $values['url'])) {
            unset($values['url']);
        } elseif ($record->exists) {
            $values += ['etag' => null, 'last_modified' => null, 'fetched_at' => null, 'attempted_at' => null, 'last_error' => null, 'busy' => null];
        }

        $record->fill($values)->save();

        // A new, re-addressed or re-enabled feed would block every slot until the next scheduled run.
        if ($record->active && FeedHealth::reason($record) !== null) {
            app(FeedFetcher::class)->refresh($record);
        }

        return $this->saved();
    }

    private function form(Feed $record, string $title): PublishForm
    {
        return PublishForm::make($this->blueprint($record))->title($title)->icon(static::ICON)
            ->values(['label' => $record->label, 'active' => $record->active]);
    }

    private function blueprint(Feed $record): Blueprint
    {
        return SetupBlueprint::make(['details' => [
            SetupBlueprint::field('label', 'text', ['validate' => ['required', 'string', 'max:255']]),
            SetupBlueprint::field('url', 'text', [
                'input_type' => 'password',
                'autocomplete' => 'off',
                'instructions' => $record->exists ? __('statamic-booking::cp.url_on_edit') : null,
                'validate' => [$record->exists ? 'nullable' : 'required', 'url:https,http,webcal', 'max:4096'],
            ]),
            SetupBlueprint::field('active', 'toggle', ['validate' => ['boolean']]),
        ]]);
    }
}

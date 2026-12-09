<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Cp;

use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Support\Setup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\CP\PublishForm;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;

/**
 * The people who take appointments. Listing and form follow the event types screen. Wave 2 knows no rights per host:
 * whoever may manage the setup sees and edits every host, the Statamic user is only stored and shown.
 */
class HostsController extends SetupListingController
{
    protected const PAGE = 'hosts';

    protected const LEAD = 'name';

    protected const ICON = 'user';

    protected const COLUMNS = [
        'name' => 'name',
        'email' => 'email',
        'user' => null,
        'event_types_count' => null,
        'active' => 'active',
        'availability_link' => null,
    ];

    protected function model(): Host
    {
        return new Host;
    }

    /** @param Host $record */
    protected function row(Model $record): array
    {
        $user = $record->user_id === null ? null : User::find($record->user_id);

        return [
            'id' => $record->id,
            'name' => $record->name,
            'email' => $record->email,
            'user' => $record->user_id === null ? null : ($user === null ? $record->user_id : self::userLabel($user)),
            'event_types_count' => $record->eventTypeQuery()->count(),
            'active' => $record->active,
            'is_default' => Host::default()->is($record),
            'edit_url' => cp_route('booking.hosts.edit', $record->id),
            'availability_url' => cp_route('booking.availability', ['host' => $record->id]),
        ];
    }

    public function index(Request $request)
    {
        if ($setup = $this->setup()) {
            return $setup;
        }
        // The default host is made on first use; the listing never shows an empty site.
        Host::default();

        return parent::index($request);
    }

    public function create(): PublishForm|Response
    {
        return $this->setup() ?? $this->form(new Host, __('statamic-booking::cp.create_hosts'))
            ->submittingTo(cp_route('booking.hosts.store'), 'POST');
    }

    public function edit(Host $record): PublishForm|Response
    {
        return $this->setup() ?? $this->form($record, $record->name)
            ->submittingTo(cp_route('booking.hosts.update', $record->id));
    }

    public function store(Request $request): array|Response
    {
        return $this->update($request, new Host);
    }

    public function update(Request $request, Host $record): array|Response
    {
        $this->authorize('manage booking setup');
        if ($setup = $this->setup()) {
            return $setup;
        }

        $blueprint = $this->blueprint();
        $values = PublishForm::make($blueprint)->submit($request->only($blueprint->fields()->all()->keys()->all()));
        $values['user_id'] = ($values['user_id'] ?? null) ?: null;
        $values['email'] = ($values['email'] ?? null) ?: null;
        $values['active'] = (bool) ($values['active'] ?? true);

        // The default host is the one every row without a host belongs to: switching it off would strand them.
        if ($record->exists && ! $values['active'] && Host::default()->is($record)) {
            return $this->refuse('active', __('statamic-booking::cp.host_default_active'));
        }

        $record->fill($values)->save();
        // Hours live on the host's own schedule row; a new host gets it right away.
        Schedule::forHost($record);

        return $this->saved();
    }

    private static function userLabel(UserContract $user): string
    {
        $name = method_exists($user, 'name') ? $user->name() : null;

        return (string) (filled($name) ? $name : $user->email());
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function setup(): ?Response
    {
        return Setup::guard(__('statamic-booking::cp.hosts'), $this->model()->getTable(), (new Schedule)->getTable());
    }

    private function form(Host $host, string $title): PublishForm
    {
        $values = $host->attributesToArray();
        $values['user_id'] = $host->user_id;
        $values['active'] = $host->exists ? $host->active : true;

        return PublishForm::make($this->blueprint())->title($title)->icon(static::ICON)->values($values);
    }

    private function blueprint(): Blueprint
    {
        $users = User::all()->mapWithKeys(fn ($user) => [(string) $user->id() => self::userLabel($user)])->all();
        asort($users);

        return SetupBlueprint::make([
            'details' => [
                SetupBlueprint::field('name', 'text', ['validate' => ['required', 'string', 'max:255']]),
                SetupBlueprint::field('email', 'text', ['input_type' => 'email', 'validate' => ['nullable', 'email', 'max:255']]),
                SetupBlueprint::field('user_id', 'select', [
                    'options' => $users,
                    'clearable' => true,
                    'instructions' => __('statamic-booking::cp.user_id_instructions'),
                    'validate' => ['nullable', (string) Rule::in(array_keys($users))],
                ]),
                SetupBlueprint::field('active', 'toggle', ['validate' => ['boolean']]),
            ],
        ]);
    }
}

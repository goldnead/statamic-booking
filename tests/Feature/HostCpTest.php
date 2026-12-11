<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Actions\DeleteHost;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * W2-6: hosts, the event type kinds, the host switcher, group sessions in the agenda, accounts per host.
 */
class HostCpTest extends TestCase
{
    private Host $main;

    private Host $second;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->main = Host::default();
        $this->second = Host::create(['name' => 'Second Host', 'email' => 'second@example.test']);
    }

    private function signIn(string ...$permissions): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-test-'.uniqid())->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    /** @param array<string, mixed> $overrides */
    private function type(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Intro', 'handle' => 'intro'.uniqid(), 'location_type' => 'link', 'location_value' => 'https://example.com/room',
            'conference_provider' => 'none', 'currency' => 'EUR', 'duration_minutes' => 30, 'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0, 'min_notice_minutes' => 0, 'max_days_ahead' => 60, 'cancel_cutoff_hours' => 24,
            'requires_confirmation' => false, 'active' => true,
        ];
    }

    private function booking(EventType $type, array $attributes = []): Booking
    {
        return Booking::create($attributes + [
            'event_type_id' => $type->id, 'host_id' => $type->host_id, 'endpoint' => 'native:test', 'external_id' => uniqid(),
            'status' => Booking::STATUS_BOOKED, 'duration_minutes' => 30, 'scheduled_at' => now()->addDay(),
            'email' => 'guest@example.test', 'name' => 'Guest',
        ]);
    }

    public function test_event_type_mail_group_is_optional_and_validated(): void
    {
        $this->signIn('manage booking setup');
        $type = $this->type();

        foreach (['Brand', 'two_brands', 'two brands', str_repeat('a', 65), 123] as $invalid) {
            $this->postJson('/cp/booking/event-types', $type + ['mail_group' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('mail_group');
        }

        $group = str_repeat('a', 62).'-0';
        $this->postJson('/cp/booking/event-types', $type + ['mail_group' => $group])->assertOk();
        $record = EventType::query()->where('handle', $type['handle'])->firstOrFail();
        $this->assertSame($group, $record->mail_group);

        $this->patchJson('/cp/booking/event-types/'.$record->id, $type + ['mail_group' => ''])->assertOk();
        $this->assertNull($record->refresh()->mail_group);

        $ungrouped = $this->type();
        $this->postJson('/cp/booking/event-types', $ungrouped)->assertOk();
        $this->assertNull(EventType::query()->where('handle', $ungrouped['handle'])->firstOrFail()->mail_group);
    }

    // --- Hosts: listing, form, permission ---

    public function test_the_hosts_pages_need_the_setup_permission(): void
    {
        $this->signIn('access bookings utility');
        foreach (['get' => '/cp/booking/hosts', 'post' => '/cp/booking/hosts', 'patch' => '/cp/booking/hosts/'.$this->second->id] as $method => $path) {
            $this->{$method.'Json'}($path, ['name' => 'X'])->assertForbidden();
        }
        $this->postJson('/cp/booking/hosts/actions', ['action' => DeleteHost::handle(), 'selections' => [$this->second->id]])->assertForbidden();
        $this->assertNotNull($this->second->fresh());
    }

    public function test_the_listing_shows_hosts_with_their_event_type_count_and_the_availability_link(): void
    {
        $this->signIn('manage booking setup');
        EventType::create($this->type(['host_id' => $this->second->id]));

        $rows = collect($this->getJson('/cp/booking/hosts')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['Second Host', 1, 'second@example.test'], [$rows[$this->second->id]['name'], $rows[$this->second->id]['event_types_count'], $rows[$this->second->id]['email']]);
        $this->assertSame(cp_route('booking.availability', ['host' => $this->second->id]), $rows[$this->second->id]['availability_url']);
        $this->assertTrue($rows[$this->main->id]['is_default']);
        $this->assertSame(0, $rows[$this->main->id]['event_types_count']);
    }

    public function test_a_new_host_gets_a_schedule_row_and_can_be_edited(): void
    {
        $this->signIn('manage booking setup');

        $this->postJson('/cp/booking/hosts', ['name' => 'Third', 'email' => 'third@example.test', 'active' => true])->assertOk();
        $host = Host::query()->where('name', 'Third')->sole();
        $this->assertTrue(Schedule::query()->where('host_id', $host->id)->exists());

        $this->patchJson("/cp/booking/hosts/{$host->id}", ['name' => 'Third B', 'email' => '', 'active' => false])->assertOk();
        $this->assertSame(['Third B', null, false], [$host->fresh()->name, $host->fresh()->email, $host->fresh()->active]);

        $this->postJson('/cp/booking/hosts', ['name' => '', 'email' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);
        $this->getJson("/cp/booking/hosts/{$host->id}/edit")->assertOk()->assertJsonPath('values.name', 'Third B');
    }

    public function test_the_main_host_cannot_be_switched_off(): void
    {
        $this->signIn('manage booking setup');

        $this->patchJson("/cp/booking/hosts/{$this->main->id}", ['name' => 'Main', 'active' => false])->assertUnprocessable()->assertJsonValidationErrors('active');
        $this->assertTrue($this->main->fresh()->active);
    }

    // --- Hosts: deletion ---

    private function deleteHost(Host $host): TestResponse
    {
        return $this->postJson('/cp/booking/hosts/actions', ['action' => DeleteHost::handle(), 'selections' => [$host->id]]);
    }

    public function test_the_main_host_cannot_be_deleted(): void
    {
        $this->signIn('manage booking setup');

        $this->deleteHost($this->main)->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.host_is_default'));
        $this->assertNotNull($this->main->fresh());
    }

    public function test_a_host_with_bookings_or_event_types_cannot_be_deleted(): void
    {
        $this->signIn('manage booking setup');
        $type = EventType::create($this->type(['host_id' => $this->second->id]));

        $this->deleteHost($this->second)->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.host_has_event_types'));

        $booking = $this->booking($type);
        $type->delete();
        $this->deleteHost($this->second)->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.host_has_bookings'));
        $this->assertNotNull($this->second->fresh());

        $booking->delete();
        $collective = EventType::create($this->type(['kind' => EventType::KIND_COLLECTIVE]));
        $collective->hosts()->sync([$this->main->id => ['required' => true], $this->second->id => ['required' => false]]);
        $this->deleteHost($this->second)->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.host_has_event_types'));
    }

    public function test_a_host_with_connected_accounts_cannot_be_deleted(): void
    {
        $this->signIn('manage booking setup');
        GoogleConnection::query()->forceCreate(['host_id' => $this->second->id, 'email' => 'a@example.test', 'access_token' => 'x', 'refresh_token' => 'y', 'status' => 'connected']);

        $this->deleteHost($this->second)->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.host_has_accounts'));
    }

    public function test_deleting_a_host_removes_its_hours_exceptions_blocks_and_feeds_only(): void
    {
        $this->signIn('manage booking setup');
        Schedule::forHost($this->second)->update(['weekly' => ['mon' => [['09:00', '10:00']]]]);
        Schedule::forHost($this->main);
        foreach ([$this->second, $this->main] as $host) {
            Override::create(['host_id' => $host->id, 'date' => '2027-01-05', 'ranges' => []]);
            Block::create(['host_id' => $host->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
            Feed::create(['host_id' => $host->id, 'label' => 'F', 'url' => 'https://calendar.example.test/'.$host->id.'.ics']);
        }

        $this->deleteHost($this->second)->assertOk()->assertJsonPath('success', true);

        $this->assertNull($this->second->fresh());
        foreach ([Schedule::class, Override::class, Block::class, Feed::class] as $model) {
            $this->assertSame(0, $model::query()->where('host_id', $this->second->id)->count(), $model);
            $this->assertSame(1, $model::query()->where('host_id', $this->main->id)->count(), $model);
        }
    }

    // --- Event type kinds ---

    public function test_a_group_type_needs_seats_and_takes_a_host(): void
    {
        $this->signIn('manage booking setup');

        $this->postJson('/cp/booking/event-types', $this->type(['kind' => 'group', 'capacity' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->postJson('/cp/booking/event-types', $this->type(['kind' => 'group', 'capacity' => 501]))
            ->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->postJson('/cp/booking/event-types', $this->type(['kind' => 'group']))
            ->assertUnprocessable()->assertJsonValidationErrors('capacity');

        $this->postJson('/cp/booking/event-types', $this->type(['kind' => 'group', 'capacity' => 12, 'host_id' => (string) $this->second->id]))->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame(['group', 12, $this->second->id], [$type->kind, $type->capacity, $type->host_id]);
    }

    public function test_a_single_type_defaults_to_the_main_host_and_drops_seats(): void
    {
        $this->signIn('manage booking setup');

        $this->postJson('/cp/booking/event-types', $this->type(['capacity' => 9]))->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame(['single', null, $this->main->id], [$type->kind, $type->capacity, $type->host_id]);
    }

    public function test_a_group_type_refuses_coaching_a_video_provider_with_an_api_and_several_durations(): void
    {
        $this->signIn('manage booking setup');
        $group = $this->type(['kind' => 'group', 'capacity' => 5]);

        $this->postJson('/cp/booking/event-types', $group + ['coaching_session_type_id' => 7])
            ->assertUnprocessable()->assertJsonValidationErrors('coaching_session_type_id');
        foreach (['google_meet', 'teams', 'zoom'] as $provider) {
            $this->postJson('/cp/booking/event-types', array_replace($group, ['conference_provider' => $provider]))
                ->assertUnprocessable()->assertJsonValidationErrors('conference_provider');
        }
        $this->postJson('/cp/booking/event-types', $group + ['durations' => [['minutes' => 30], ['minutes' => 60]]])
            ->assertUnprocessable()->assertJsonValidationErrors('durations');
        $this->assertSame(0, EventType::query()->count());

        // A fixed link is fine.
        $this->postJson('/cp/booking/event-types', array_replace($group, ['conference_provider' => 'link']))->assertOk();
    }

    public function test_a_collective_type_needs_two_hosts_one_of_them_required_and_no_coaching(): void
    {
        $this->signIn('manage booking setup');
        $collective = $this->type(['kind' => 'collective']);
        $one = [['host' => (string) $this->main->id, 'required' => true]];
        $none = [['host' => (string) $this->main->id, 'required' => false], ['host' => (string) $this->second->id, 'required' => false]];
        $both = [['host' => (string) $this->main->id, 'required' => true], ['host' => (string) $this->second->id, 'required' => false]];

        $this->postJson('/cp/booking/event-types', $collective + ['participants' => $one])->assertUnprocessable()->assertJsonValidationErrors('participants');
        $this->postJson('/cp/booking/event-types', $collective + ['participants' => $none])->assertUnprocessable()->assertJsonValidationErrors('participants');
        $this->postJson('/cp/booking/event-types', $collective)->assertUnprocessable()->assertJsonValidationErrors('participants');
        $this->postJson('/cp/booking/event-types', $collective + ['participants' => $both, 'coaching_session_type_id' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('coaching_session_type_id');
        $this->assertSame(0, EventType::query()->count());

        foreach (['google_meet', 'teams', 'zoom'] as $provider) {
            $this->postJson('/cp/booking/event-types', array_replace($collective, ['conference_provider' => $provider]) + ['participants' => $both])
                ->assertUnprocessable()->assertJsonValidationErrors('conference_provider');
        }
        $this->assertSame(0, EventType::query()->count());

        $this->postJson('/cp/booking/event-types', $collective + ['participants' => $both])->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame([$this->main->id => true, $this->second->id => false], $type->hosts->mapWithKeys(fn (Host $host) => [$host->id => (bool) $host->pivot->required])->all());

        $values = $this->getJson("/cp/booking/event-types/{$type->id}/edit")->assertOk()->assertJsonPath('values.kind', 'collective')->json('values.participants');
        $this->assertEquals([$this->main->id, $this->second->id], array_column($values, 'host'));
    }

    public function test_the_conference_hint_of_a_type_looks_at_the_target_calendar_of_its_own_host(): void
    {
        $this->signIn('manage booking setup');
        // Only the second host has a Google calendar to write to; the default host has none.
        $account = GoogleConnection::create([
            'email' => 'second@example.test', 'host_id' => $this->second->id, 'access_token' => 'ya29.access',
            'access_expires_at' => now()->addHour(), 'refresh_token' => '1//refresh', 'scope' => 'x', 'connected_at' => now(),
        ]);
        GoogleCalendarEntry::create([
            'google_id' => $account->id, 'calendar_id' => 'second', 'summary' => 'Second', 'is_primary' => true,
            'writable' => true, 'read_busy' => false, 'is_target' => true, 'fetched_at' => now(), 'busy' => [],
        ]);
        $mine = EventType::create($this->type(['host_id' => $this->main->id]));
        $theirs = EventType::create($this->type(['host_id' => $this->second->id]));
        $hint = 'Google Meet needs a Google calendar as the target';

        $this->assertStringContainsString($hint, (string) $this->getJson("/cp/booking/event-types/{$mine->id}/edit")->assertOk()->getContent());
        $this->assertStringNotContainsString($hint, (string) $this->getJson("/cp/booking/event-types/{$theirs->id}/edit")->assertOk()->getContent());
    }

    public function test_the_event_type_list_shows_the_kind_and_the_form_asks_who_takes_part_right_after_the_name(): void
    {
        $this->signIn('manage booking setup');
        $single = EventType::create($this->type(['handle' => 'one']));
        EventType::create($this->type(['handle' => 'many', 'kind' => EventType::KIND_GROUP, 'capacity' => 4]));

        $rows = $this->getJson('/cp/booking/event-types?sort=kind')->assertOk()->assertJsonPath('meta.columns.1.field', 'kind')->json('data');
        $this->assertSame(
            [__('statamic-booking::cp.option_group'), __('statamic-booking::cp.option_single')],
            array_column($rows, 'kind'),
        );

        $sections = collect($this->getJson("/cp/booking/event-types/{$single->id}/edit")->assertOk()->json('blueprint.tabs.0.sections'));
        $this->assertSame([__('statamic-booking::cp.details'), __('statamic-booking::cp.attendance')], $sections->take(2)->pluck('display')->all());
        $this->assertSame(['title', 'handle', 'description'], array_column($sections[0]['fields'], 'handle'));
        $this->assertSame('kind', $sections[1]['fields'][0]['handle']);
    }

    public function test_changing_the_kind_back_to_single_drops_the_participants(): void
    {
        $this->signIn('manage booking setup');
        $type = EventType::create($this->type(['kind' => 'collective']));
        $type->hosts()->sync([$this->main->id => ['required' => true], $this->second->id => ['required' => false]]);

        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->type(['handle' => $type->handle, 'kind' => 'single']))->assertOk();

        $this->assertSame('single', $type->fresh()->kind);
        $this->assertSame(0, $type->hosts()->count());
    }

    public function test_the_kind_of_a_type_with_bookings_cannot_change(): void
    {
        $this->signIn('manage booking setup');
        $type = EventType::create($this->type());
        $this->booking($type);

        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->type(['handle' => $type->handle, 'kind' => 'group', 'capacity' => 4]))
            ->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->assertSame('single', $type->fresh()->kind);

        // The same kind saves as before.
        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->type(['handle' => $type->handle, 'title' => 'Renamed']))->assertOk();
    }

    // --- Availability and accounts ---

    public function test_the_availability_screen_offers_the_host_switcher_only_with_several_hosts(): void
    {
        $this->signIn('manage booking setup');

        $fields = fn () => collect($this->getJson('/cp/booking/availability?host='.$this->main->id)->assertOk()->json('blueprint.tabs.0.sections.0.fields'))->pluck('component');
        $this->assertContains('host_switcher', $fields()->all());

        $this->second->delete();
        $this->assertNotContains('host_switcher', $fields()->all());
    }

    public function test_an_account_moves_to_another_host(): void
    {
        $account = GoogleConnection::query()->forceCreate(['email' => 'a@example.test', 'access_token' => 'x', 'refresh_token' => 'y', 'status' => 'connected']);
        $this->assertSame($this->main->id, $account->fresh()->host_id);

        $this->signIn('access bookings utility');
        $this->patchJson("/cp/booking/accounts/google/{$account->id}/host", ['host_id' => $this->second->id])->assertForbidden();

        $this->signIn('manage booking setup');
        $this->patchJson("/cp/booking/accounts/google/{$account->id}/host", ['host_id' => 999])->assertUnprocessable();
        $this->patchJson("/cp/booking/accounts/google/{$account->id}/host", ['host_id' => $this->second->id])->assertRedirect();
        $this->assertSame($this->second->id, $account->fresh()->host_id);

        $page = $this->getJson('/cp/booking/google', ['X-Inertia' => 'true'])->assertOk();
        $page->assertJsonPath('props.accounts.0.hostId', $this->second->id)
            ->assertJsonPath('props.hosts.1.label', 'Second Host')
            ->assertJsonPath('props.accounts.0.urls.host', cp_route('booking.accounts.host', ['provider' => 'google', 'account' => $account->id]));
    }

    // --- Agenda: group sessions and the host filter ---

    private function openSession(CarbonImmutable $start, int $guests): GroupSession
    {
        $type = EventType::create($this->type(['kind' => 'group', 'capacity' => 5, 'host_id' => $this->second->id, 'title' => 'Chorprobe']));
        $session = GroupSession::create(['event_type_id' => $type->id, 'host_id' => $this->second->id, 'starts_at' => $start, 'capacity' => 5]);
        foreach (range(1, $guests) as $number) {
            $this->booking($type, ['session_id' => $session->id, 'scheduled_at' => $start, 'name' => "Guest $number", 'email' => "g$number@example.test"]);
        }

        return $session;
    }

    public function test_the_agenda_does_not_ask_the_database_again_for_every_session(): void
    {
        $this->signIn('access bookings utility', 'manage bookings');
        $start = CarbonImmutable::now('UTC')->addDay()->setTime(8, 0);
        $range = ['from' => $start->subDay()->toDateString(), 'to' => $start->addDays(2)->toDateString()];
        $queries = function () use ($range): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/cp/booking/agenda/events?'.http_build_query($range))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->openSession($start, 2);
        $one = $queries();
        foreach (range(1, 4) as $hour) {
            $this->openSession($start->addHours($hour), 2);
        }

        $this->assertSame($one, $queries(), 'five sessions cost the same number of queries as one');
    }

    public function test_a_group_session_is_one_entry_in_the_agenda(): void
    {
        $this->signIn('access bookings utility', 'manage bookings');
        $start = CarbonImmutable::now('UTC')->addDay()->setTime(10, 0);
        $session = $this->openSession($start, 3);
        $single = $this->booking(EventType::create($this->type(['title' => 'Solo'])), ['scheduled_at' => $start->addHours(3), 'name' => 'Alone']);
        $range = ['from' => $start->subDay()->toDateString(), 'to' => $start->addDays(2)->toDateString()];

        $events = collect($this->getJson('/cp/booking/agenda/events?'.http_build_query($range))->assertOk()->json('bookings'));

        $this->assertCount(2, $events);
        $entry = $events->firstWhere('session_id', $session->id);
        $this->assertSame(['s'.$session->id, 3, 5, 'Chorprobe (3/5)'], [$entry['id'], $entry['seats_taken'], $entry['capacity'], $entry['name']]);
        $this->assertSame(['Guest 1', 'Guest 2', 'Guest 3'], array_column($entry['guests'], 'name'));
        $this->assertSame($single->id, $events->firstWhere('name', 'Alone')['id']);
        $this->assertArrayNotHasKey('session_id', $events->firstWhere('name', 'Alone'));
    }

    public function test_the_agenda_filters_by_host(): void
    {
        $this->signIn('access bookings utility');
        $start = CarbonImmutable::now('UTC')->addDay()->setTime(10, 0);
        $this->openSession($start, 1);
        $this->booking(EventType::create($this->type(['host_id' => $this->main->id])), ['host_id' => $this->main->id, 'scheduled_at' => $start, 'name' => 'Main guest']);
        $range = '&from='.$start->subDay()->toDateString().'&to='.$start->addDay()->toDateString();

        $this->getJson('/cp/booking/agenda/events?host='.$this->second->id.$range)->assertOk()->assertJsonCount(1, 'bookings');
        $this->getJson('/cp/booking/agenda/events?host='.$this->main->id.$range)->assertOk()->assertJsonCount(1, 'bookings')->assertJsonPath('bookings.0.name', 'Main guest');
        $this->getJson('/cp/booking/agenda/events?'.ltrim($range, '&'))->assertOk()->assertJsonCount(2, 'bookings');

        $page = $this->getJson('/cp/booking/agenda?host='.$this->second->id, ['X-Inertia' => 'true'])->assertOk();
        $page->assertJsonPath('props.host', $this->second->id)->assertJsonCount(2, 'props.hosts');
    }

    public function test_the_session_detail_lists_the_guests_with_their_status(): void
    {
        $this->signIn('access bookings utility', 'manage bookings');
        $session = $this->openSession(CarbonImmutable::now('UTC')->addDay()->setTime(10, 0), 2);

        $this->getJson("/cp/booking/agenda/sessions/{$session->id}")->assertOk()
            ->assertJsonPath('seats_taken', 2)->assertJsonPath('capacity', 5)->assertJsonPath('can_cancel', true)
            ->assertJsonPath('guests.0.name', 'Guest 1')->assertJsonPath('guests.0.status', Booking::STATUS_BOOKED);

        $this->signIn('access bookings utility');
        $this->getJson("/cp/booking/agenda/sessions/{$session->id}")->assertOk()->assertJsonPath('can_cancel', false);
    }

    public function test_cancelling_a_session_needs_the_permission_and_cancels_every_guest(): void
    {
        $session = $this->openSession(CarbonImmutable::now('UTC')->addDay()->setTime(10, 0), 3);

        $this->signIn('access bookings utility');
        $this->postJson("/cp/booking/agenda/sessions/{$session->id}/cancel")->assertForbidden();
        $this->assertSame(GroupSession::STATUS_OPEN, $session->fresh()->status);

        $this->signIn('access bookings utility', 'manage bookings');
        $this->post("/cp/booking/agenda/sessions/{$session->id}/cancel")
            ->assertRedirect()->assertSessionHas('success', __('statamic-booking::cp.agenda.session_cancelled', ['count' => 3]));
        $this->assertSame(GroupSession::STATUS_CANCELLED, $session->fresh()->status);
        $this->assertSame(3, Booking::query()->where('status', Booking::STATUS_CANCELLED)->count());

        // A second click does nothing and says so.
        $this->post("/cp/booking/agenda/sessions/{$session->id}/cancel")->assertRedirect()->assertSessionHas('error');
    }
}

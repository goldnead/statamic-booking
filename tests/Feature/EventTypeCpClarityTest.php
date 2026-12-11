<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Fieldtypes\DurationUnit;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\User;
use Statamic\Fields\Field;

/** The event type form says what its fields do: units next to the numbers, a coaching choice that can be off, a link that may be a page. */
class EventTypeCpClarityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-clarity')->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email('clarity@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    /** @return array<string, mixed> */
    private function data(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Intro', 'handle' => 'intro', 'duration_minutes' => 30, 'currency' => 'EUR', 'location_type' => 'link',
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0, 'min_notice_minutes' => 720, 'max_days_ahead' => 30,
            'cancel_cutoff_hours' => 24, 'requires_confirmation' => false, 'active' => true, 'questions' => [],
        ];
    }

    /** @return array<string, array<string, mixed>> The blueprint's fields by handle. */
    private function fields(string $url): array
    {
        $fields = [];
        foreach ($this->getJson($url)->assertOk()->json('blueprint.tabs.0.sections') as $section) {
            foreach ($section['fields'] as $field) {
                $fields[$field['handle']] = $field;
            }
        }

        return $fields;
    }

    private function unit(array $config): DurationUnit
    {
        return (new DurationUnit)->setField(new Field('x', ['type' => 'duration_unit'] + $config));
    }

    public function test_a_duration_field_holds_a_plain_integer_in_the_unit_of_its_column(): void
    {
        $type = $this->unit(['base' => 'minutes', 'units' => ['minutes', 'hours', 'days']]);

        $this->assertSame(720, $type->process('720'));
        $this->assertSame(720, $type->preProcess(720));
        $this->assertNull($type->process(''));
        $this->assertNull($type->process(null));
        $this->assertSame(0, $type->process(0));
    }

    public function test_invalid_duration_values_are_preserved_for_validation(): void
    {
        $fieldtype = $this->unit(['base' => 'minutes']);
        $type = EventType::create($this->data());
        foreach (['1.5', 'abc', '1e3'] as $value) {
            $this->assertSame($value, $fieldtype->process($value));
            $this->patchJson("/cp/booking/event-types/{$type->id}", $this->data(['slot_interval_minutes' => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors('slot_interval_minutes');
        }
        $this->assertNull($type->refresh()->slot_interval_minutes);
    }

    public function test_the_units_on_offer_are_sized_in_the_unit_of_the_column(): void
    {
        $this->assertSame(
            [['minutes', 1], ['hours', 60], ['days', 1440]],
            array_map(fn (array $unit) => [$unit['value'], $unit['factor']], $this->unit(['base' => 'minutes', 'units' => ['minutes', 'hours', 'days']])->preload()['units']),
        );
        // A column counted in hours cannot be asked in minutes, and a column counted in days offers weeks, not hours.
        $this->assertSame(
            [['hours', 1], ['days', 24]],
            array_map(fn (array $unit) => [$unit['value'], $unit['factor']], $this->unit(['base' => 'hours', 'units' => ['minutes', 'hours', 'days']])->preload()['units']),
        );
        $this->assertSame(
            [['days', 1], ['weeks', 7]],
            array_map(fn (array $unit) => [$unit['value'], $unit['factor']], $this->unit(['base' => 'days', 'units' => ['hours', 'days', 'weeks']])->preload()['units']),
        );
    }

    public function test_the_time_fields_use_the_unit_field_and_keep_their_limits_in_the_column_unit(): void
    {
        $fields = $this->fields('/cp/booking/event-types/create');

        foreach (['duration_minutes', 'buffer_before_minutes', 'buffer_after_minutes', 'min_notice_minutes', 'max_days_ahead', 'slot_interval_minutes', 'cancel_cutoff_hours', 'reminder_minutes_before'] as $handle) {
            $this->assertSame('duration_unit', $fields[$handle]['type'], $handle);
        }
        $this->assertSame('integer', $fields['daily_limit']['type']);
        $this->assertSame('hours', $fields['cancel_cutoff_hours']['base']);

        // Nothing changes for the values: the old integer in, the same integer out.
        $this->postJson('/cp/booking/event-types', $this->data(['min_notice_minutes' => 720, 'cancel_cutoff_hours' => 48, 'max_days_ahead' => 14]))->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame([720, 48, 14], [$type->min_notice_minutes, $type->cancel_cutoff_hours, $type->max_days_ahead]);
    }

    public function test_a_new_type_reminds_a_day_ahead_and_an_existing_type_without_a_reminder_keeps_none(): void
    {
        $this->getJson('/cp/booking/event-types/create')->assertJsonPath('values.reminder_minutes_before', 1440);

        $type = EventType::create($this->data(['reminder_minutes_before' => null]));
        $this->getJson("/cp/booking/event-types/{$type->id}/edit")->assertJsonPath('values.reminder_minutes_before', null);

        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->data())->assertOk();
        $this->assertNull($type->refresh()->reminder_minutes_before);
    }

    public function test_coaching_mode_has_an_off_choice_that_is_stored_as_nothing(): void
    {
        $fields = $this->fields('/cp/booking/event-types/create');
        $this->assertSame('off', $fields['coaching_mode']['default']);
        $this->assertSame(['off', 'track', 'credit'], array_keys($fields['coaching_mode']['options']));

        $this->postJson('/cp/booking/event-types', $this->data(['coaching_mode' => 'off']))->assertOk();
        $type = EventType::query()->sole();
        $this->assertNull($type->coaching_mode);
        $this->getJson("/cp/booking/event-types/{$type->id}/edit")->assertJsonPath('values.coaching_mode', 'off');

        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->data(['coaching_mode' => 'track', 'coaching_session_type_id' => 4]))->assertOk();
        $this->assertSame(['track', 4], [$type->refresh()->coaching_mode, $type->coaching_session_type_id]);

        // Switching it off again lets go of the type the hidden select still holds.
        $this->patchJson("/cp/booking/event-types/{$type->id}", $this->data(['coaching_mode' => 'off', 'coaching_session_type_id' => 4]))->assertOk();
        $this->assertSame([null, null], [$type->refresh()->coaching_mode, $type->coaching_session_type_id]);
    }

    public function test_without_the_coaching_addon_the_type_field_stays_out_of_sight_but_in_the_blueprint(): void
    {
        $this->assertFalse(class_exists('Goldnead\\Coaching\\Models\\CoachingSessionType'));

        $field = $this->fields('/cp/booking/event-types/create')['coaching_session_type_id'];
        $this->assertSame('hidden', $field['visibility']);
        $this->assertSame('integer', $field['type']);
    }

    public function test_the_redirect_is_a_page_or_a_web_address_and_an_old_address_stays_as_it_is(): void
    {
        $this->assertSame('link', $this->fields('/cp/booking/event-types/create')['redirect_url']['type']);

        Collection::make('pages')->routes('/{slug}')->save();
        $page = Entry::make()->collection('pages')->slug('danke');
        $page->save();
        $entryUrl = 'entry::'.$page->id();

        $this->postJson('/cp/booking/event-types', $this->data(['redirect_url' => $entryUrl]))->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame($entryUrl, $type->redirect_url);
        $updateUrl = "/cp/booking/event-types/{$type->id}";

        foreach (['entry::missing', '//evil.test', '/\evil.test', '/'.str_repeat('a', 2048)] as $bad) {
            $this->patchJson($updateUrl, $this->data(['redirect_url' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors('redirect_url');
        }
        $this->assertSame($entryUrl, $type->refresh()->redirect_url);
        $this->patchJson($updateUrl, $this->data(['redirect_url' => '/f/danke']))->assertOk();
        $this->assertSame('/f/danke', $type->refresh()->redirect_url);

        $this->postJson('/cp/booking/event-types', $this->data(['handle' => 'two', 'redirect_url' => 'https://example.test/thanks']))->assertOk();
        $this->assertSame('https://example.test/thanks', EventType::query()->where('handle', 'two')->sole()->redirect_url);
        $this->getJson('/cp/booking/event-types/'.EventType::query()->where('handle', 'two')->sole()->id.'/edit')
            ->assertJsonPath('values.redirect_url', 'https://example.test/thanks');

        foreach (['@child', 'javascript:alert(1)', 'example.test/thanks'] as $index => $bad) {
            $this->postJson('/cp/booking/event-types', $this->data(['handle' => "bad-$index", 'redirect_url' => $bad]))
                ->assertUnprocessable()->assertJsonValidationErrors('redirect_url');
        }

        $this->postJson('/cp/booking/event-types', $this->data(['handle' => 'none', 'redirect_url' => '']))->assertOk();
        $this->assertNull(EventType::query()->where('handle', 'none')->sole()->redirect_url);
    }

    public function test_a_redirect_to_a_page_of_the_site_becomes_that_pages_address_after_the_booking(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['10:00', '11:30']]]]);
        Collection::make('pages')->routes('/{slug}')->save();
        $page = Entry::make()->collection('pages')->slug('danke')->data(['title' => 'Danke'])->published(true);
        $page->save();
        $draft = Entry::make()->collection('pages')->slug('entwurf')->data(['title' => 'Entwurf'])->published(false);
        $draft->save();

        $type = EventType::create($this->data(['handle' => 'intro', 'duration_minutes' => 30, 'redirect_url' => 'entry::'.$page->id()]));
        $guest = ['start' => '2026-12-08T10:00:00Z', 'name' => 'Maria', 'email' => 'guest@example.com'];
        $response = $this->postJson('/!/statamic-booking/native/intro/book', $guest)->assertOk();
        $this->assertStringStartsWith($page->absoluteUrl().'?booking_status=booked&event_type=intro', $response->json('redirect_url'));

        // An unpublished page leads nowhere: the guest keeps the manage link.
        $type->update(['redirect_url' => 'entry::'.$draft->id()]);
        $this->postJson('/!/statamic-booking/native/intro/book', ['start' => '2026-12-08T10:30:00Z'] + $guest)->assertOk()->assertJsonMissingPath('redirect_url');
    }

    public function test_the_toggles_and_the_duration_choice_explain_themselves(): void
    {
        $fields = $this->fields('/cp/booking/event-types/create');

        foreach (['requires_confirmation', 'active', 'coaching_mode', 'min_notice_minutes', 'reminder_minutes_before', 'durations'] as $handle) {
            $this->assertNotEmpty($fields[$handle]['instructions'] ?? null, $handle);
        }
        $this->assertStringContainsString('404', $fields['active']['instructions']);
        $this->assertStringContainsString('only one duration', $fields['durations']['instructions']);
    }
}

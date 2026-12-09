<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class EventTypeValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-test')->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email('setup@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    public function test_an_appointment_may_last_at_most_one_day(): void
    {
        $this->postJson('/cp/booking/event-types', $this->data(['duration_minutes' => 1441]))
            ->assertUnprocessable()->assertJsonValidationErrors('duration_minutes');

        $this->postJson('/cp/booking/event-types', $this->data(['duration_minutes' => 1440]))->assertOk();
        $this->assertSame(1440, EventType::query()->sole()->duration_minutes);
    }

    public function test_reserved_route_words_cannot_be_event_type_handles(): void
    {
        foreach (['embed', 'once', 'manage', 'booked', 'assets', 'feed', 'slots', 'days'] as $handle) {
            $this->postJson('/cp/booking/event-types', $this->data(['handle' => $handle]))
                ->assertUnprocessable()->assertJsonValidationErrors('handle');
        }
        $this->assertSame(0, EventType::query()->count());

        foreach (['en' => 'is reserved for booking routes', 'de' => 'für Buchungspfade reserviert'] as $locale => $text) {
            app()->setLocale($locale);
            $this->postJson('/cp/booking/event-types', $this->data(['handle' => 'embed']))
                ->assertJsonPath('errors.handle.0', fn (string $message) => str_contains($message, $text));
        }

        $this->postJson('/cp/booking/event-types', $this->data(['handle' => 'embed-intro']))->assertOk();
    }

    public static function addresses(): array
    {
        return [
            'link without a scheme' => ['link', 'example.com/meet', false],
            'link with a script' => ['link', 'javascript:alert(1)', false],
            'link with ftp' => ['link', 'ftp://example.com/room', false],
            'link text' => ['link', 'Zoom, Link folgt', false],
            'https link' => ['link', 'https://example.com/meet', true],
            'http link' => ['link', 'http://example.com/meet', true],
            'empty link' => ['link', null, true],
            'address is free text' => ['address', 'Musterstraße 1, 10115 Berlin', true],
            'phone is free text' => ['phone', '+49 30 123456', true],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_link_location_must_be_a_web_address(string $type, ?string $value, bool $valid): void
    {
        $response = $this->postJson('/cp/booking/event-types', $this->data(['location_type' => $type, 'location_value' => $value]));

        if ($valid) {
            $response->assertOk();
            $this->assertSame(1, EventType::query()->count());
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('location_value');
            $this->assertSame(0, EventType::query()->count());
        }
    }

    public function test_duration_grid_sets_defaults_and_uses_only_the_price_field(): void
    {
        $durations = [
            ['minutes' => 60, 'price' => '25.50', 'label' => 'Regular'],
            ['minutes' => 90, 'price' => '30', 'price_cents' => 1],
        ];
        $this->postJson('/cp/booking/event-types', $this->data(['durations' => $durations, 'redirect_url' => 'http://example.test/thanks']))->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame(60, $type->duration_minutes);
        $this->assertSame(2550, $type->price_cents);
        // assertEquals: MySQL's JSON type reorders object keys.
        $this->assertEquals([
            ['minutes' => 60, 'price_cents' => 2550, 'label' => 'Regular'],
            ['minutes' => 90, 'price_cents' => 3000, 'label' => null],
        ], $type->durations);
        $this->assertSame('http://example.test/thanks', $type->redirect_url);
        $this->getJson('/cp/booking/event-types/'.$type->id.'/edit')->assertOk()->assertJsonPath('values.durations.0.price', '25.50');
    }

    public static function invalidFormSettings(): array
    {
        $free = ['minutes' => 30];
        $paid = ['minutes' => 60, 'price' => '12.00'];

        return [
            'one duration' => [['durations' => [$free]], 'durations'],
            'seven durations' => [['durations' => array_fill(0, 7, $free)], 'durations'],
            'duplicate minutes' => [['durations' => [$free, $free]], 'durations.1.minutes'],
            'mixed prices' => [['durations' => [$free, $paid]], 'durations.1.price'],
            'free options on paid type' => [['price' => '20', 'durations' => [$free, ['minutes' => 60]]], 'durations.0.price'],
            'coaching' => [['durations' => [$free, ['minutes' => 60]], 'coaching_session_type_id' => 1], 'durations'],
            'redirect with javascript' => [['redirect_url' => 'javascript:alert(1)'], 'redirect_url'],
            'redirect with data' => [['redirect_url' => 'data:text/html,test'], 'redirect_url'],
            'redirect without scheme' => [['redirect_url' => '//example.test'], 'redirect_url'],
            'eleven questions' => [['questions' => array_fill(0, 11, ['handle' => 'a', 'label' => 'A', 'type' => 'text'])], 'questions'],
            'radio without options' => [['questions' => [['handle' => 'a', 'label' => 'A', 'type' => 'radio']]], 'questions.0.options'],
        ];
    }

    #[DataProvider('invalidFormSettings')]
    public function test_invalid_form_settings_are_rejected(array $overrides, string $field): void
    {
        $this->postJson('/cp/booking/event-types', $this->data($overrides))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, EventType::query()->count());
    }

    /** @param array<string, mixed> $overrides */
    private function data(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Consultation',
            'handle' => 'consultation',
            'duration_minutes' => 45,
            'currency' => 'EUR',
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 5,
            'min_notice_minutes' => 0,
            'max_days_ahead' => 30,
            'cancel_cutoff_hours' => 24,
            'location_type' => 'link',
            'requires_confirmation' => false,
            'active' => true,
        ];
    }
}

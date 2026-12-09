<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class SingleLinkTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private const CP = '/cp/booking/single-links';

    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com', 'start' => '2026-12-08T10:00:00Z'];

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Mail::fake();
        Http::preventStrayRequests();
        Schedule::current()->update(['weekly' => ['tue' => [['09:00', '17:00']]]]);
        $this->type = EventType::create(['handle' => 'intro', 'title' => 'Intro call', 'duration_minutes' => 30]);
    }

    public function test_cp_creates_lists_and_deletes_a_link(): void
    {
        $this->signIn(true);
        $this->post(self::CP, ['event_type_id' => $this->type->id, 'note' => 'Private note', 'expires_in_days' => 2])
            ->assertRedirect(self::CP);

        $link = SingleLink::query()->sole();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $link->token);
        $this->assertSame(hash('sha256', $link->token), $link->getRawOriginal('token_hash'));
        $this->assertStringNotContainsString($link->token, $link->getRawOriginal('token'));
        $this->assertSame('2026-12-09T08:00:00Z', $link->expires_at->toIso8601ZuluString());
        $url = route('statamic-booking.native.once', $link->token);

        $this->get(self::CP)->assertOk()->assertInertia(fn ($page) => $page
            ->component('statamic-booking::SingleLinks/Index')
            ->where('rows.0.eventType', 'Intro call')
            ->where('rows.0.note', 'Private note')
            ->where('rows.0.status', 'open')
            ->where('rows.0.url', $url)
            ->where('createdUrl', $url));

        $page = $this->get($url)->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('name="once" value="'.$link->token.'"', false)->assertDontSee('Private note');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $this->delete(self::CP.'/'.$link->id)->assertRedirect(self::CP)->assertSessionHas('success', 'Link deleted.');
        $this->get($url)->assertNotFound();
    }

    public function test_the_event_type_id_is_an_integer_even_when_the_driver_returns_strings(): void
    {
        $link = SingleLink::issue($this->type->id);
        $raw = new SingleLink;
        $raw->setRawAttributes(['event_type_id' => (string) $this->type->id]);

        $this->assertSame($this->type->id, $raw->event_type_id);
        $this->assertSame($this->type->id, $link->fresh()->event_type_id);
    }

    public function test_cp_mutations_and_listing_require_setup_permissions(): void
    {
        $this->signIn(false);
        $link = SingleLink::issue($this->type->id);

        $this->getJson(self::CP)->assertForbidden();
        $this->postJson(self::CP, ['event_type_id' => $this->type->id])->assertForbidden();
        $this->deleteJson(self::CP.'/'.$link->id)->assertForbidden();
        $this->assertSame(1, SingleLink::query()->count());
    }

    public function test_cp_validates_the_new_link_parameters(): void
    {
        $this->signIn(true);
        $this->type->update(['active' => false]);
        $this->postJson(self::CP, ['event_type_id' => $this->type->id, 'note' => str_repeat('x', 256), 'expires_in_days' => -1])
            ->assertUnprocessable()->assertJsonValidationErrors(['event_type_id', 'note', 'expires_in_days']);
    }

    public function test_redeeming_once_leaves_public_booking_open_and_cancellation_does_not_restore_the_link(): void
    {
        $link = SingleLink::issue($this->type->id);
        $url = self::PREFIX.'once/'.$link->token;
        $this->get($url)->assertOk();

        $result = $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => $link->token])->assertOk()
            ->assertJsonPath('status', Booking::STATUS_BOOKED);
        $booking = Booking::query()->sole();
        $this->assertSame($booking->external_id, $link->refresh()->booking_external_id);
        $this->assertNotNull($link->used_at);

        $this->get($url)->assertGone()->assertSee('This link has already been used.');
        $this->postJson(self::PREFIX.'intro/book', array_replace(self::GUEST, ['start' => '2026-12-08T11:00:00Z', 'once' => $link->token]))
            ->assertGone()->assertJsonPath('message', 'This link has already been used.');

        $this->postJson($result->json('manage_url').'/cancel')->assertOk();
        $this->get($url)->assertGone()->assertSee('This link has already been used.');
        $this->postJson(self::PREFIX.'intro/book', array_replace(self::GUEST, ['start' => '2026-12-08T11:00:00Z']))
            ->assertOk();
    }

    public function test_a_single_use_link_books_the_chosen_duration_and_is_spent_once(): void
    {
        $this->type->update(['durations' => [
            ['minutes' => 30, 'price_cents' => null, 'label' => null],
            ['minutes' => 60, 'price_cents' => null, 'label' => null],
        ]]);
        $link = SingleLink::issue($this->type->id);
        $url = route('statamic-booking.native.once', $link->token);

        $this->get($url.'?booking_type=intro&booking_duration=60')->assertOk()
            ->assertSee('name="duration" value="60"', false);
        $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => $link->token, 'duration' => 60])->assertOk();
        $this->assertSame(60, Booking::query()->sole()->duration_minutes);
        $this->postJson(self::PREFIX.'intro/book', ['start' => '2026-12-08T11:00:00Z', 'once' => $link->token, 'duration' => 60] + self::GUEST)
            ->assertStatus(410);
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_expired_unknown_and_inactive_links_are_unavailable(): void
    {
        $expired = SingleLink::issue($this->type->id, expiresAt: CarbonImmutable::now());
        $open = SingleLink::issue($this->type->id);
        $unknown = str_repeat('x', 40);

        $this->get(self::PREFIX.'once/'.$expired->token)->assertGone()->assertSee('This link has expired.')
            ->assertHeader('X-Robots-Tag', 'noindex');
        $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => $expired->token])->assertGone()
            ->assertJsonPath('message', 'This link has expired.');
        $this->get(self::PREFIX.'once/'.$unknown)->assertNotFound();
        $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => $unknown])->assertGone();
        $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => ['invalid']])->assertGone();
        $this->type->update(['active' => false]);
        $this->get(self::PREFIX.'once/'.$open->token)->assertNotFound();
    }

    public function test_a_link_cannot_be_used_to_book_another_event_type(): void
    {
        $link = SingleLink::issue($this->type->id);
        EventType::create(['handle' => 'other', 'title' => 'Other', 'duration_minutes' => 30]);
        $this->postJson(self::PREFIX.'other/book', self::GUEST + ['once' => $link->token])->assertGone();
        $this->assertNull($link->refresh()->used_at);
        $this->assertSame(0, Booking::query()->count());
    }

    public function test_the_link_remains_open_after_a_slot_conflict_or_invalid_form(): void
    {
        $link = SingleLink::issue($this->type->id);
        $url = self::PREFIX.'once/'.$link->token;
        $this->postJson(self::PREFIX.'intro/book', self::GUEST)->assertOk();
        $this->postJson(self::PREFIX.'intro/book', self::GUEST + ['once' => $link->token])->assertConflict();
        $this->assertNull($link->refresh()->used_at);
        $this->assertNull($link->booking_external_id);

        $this->post(self::PREFIX.'intro/book', [
            'start' => self::GUEST['start'], '_booking_type' => 'intro', 'once' => $link->token,
        ])->assertRedirect($url)->assertSessionHasErrors(['name', 'email']);
        $this->get($url)->assertOk()->assertSee('The email field is required.');

        $this->post(self::PREFIX.'intro/book', array_replace(self::GUEST, ['start' => '2026-12-08T11:00:00Z', 'once' => $link->token]))
            ->assertRedirectContains('/native/manage/');
        $this->get($url)->assertGone();
    }

    private function signIn(bool $setup): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-test-'.uniqid())->addPermission('access cp');
        if ($setup) {
            $role->addPermission('manage booking setup');
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }
}

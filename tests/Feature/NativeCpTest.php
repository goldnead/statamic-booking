<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Actions\CancelBooking;
use Goldnead\StatamicBooking\Actions\ConfirmBooking;
use Goldnead\StatamicBooking\Actions\DeleteCalendarFeed;
use Goldnead\StatamicBooking\Actions\DeleteEventType;
use Goldnead\StatamicBooking\Actions\RefreshCalendarFeed;
use Goldnead\StatamicBooking\Actions\RejectBooking;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedFetcher;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class NativeCpTest extends TestCase
{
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

    public static function pages(): array
    {
        return [
            ['/cp/booking/event-types', 'manage booking setup'],
            ['/cp/booking/availability', 'manage booking setup'],
            ['/cp/booking/calendars', 'manage booking setup'],
            ['/cp/utilities/bookings', 'access bookings utility'],
        ];
    }

    #[DataProvider('pages')]
    public function test_index_permissions(string $page, string $permission): void
    {
        $this->signIn();
        $this->getJson($page)->assertForbidden();
        $this->signIn($permission);
        $this->get($page)->assertOk();
    }

    public function test_event_type_publish_form_and_persistence(): void
    {
        $this->signIn('manage booking setup');
        $migration = require __DIR__.'/../../database/migrations/2026_12_09_000300_add_coaching_to_event_types.php';
        $migration->down();
        $this->getJson('/cp/booking/event-types/create')
            ->assertOk()->assertJsonPath('submitMethod', 'POST')->assertDontSee('coaching_mode');
        $migration->up();
        // DDL commits implicitly on MySQL; the savepoint the controller's lock row needs wants a transaction again.
        $this->restartTransaction();
        $this->getJson('/cp/booking/event-types/create')->assertOk()->assertSee('coaching_mode')->assertSee('coaching_session_type_id');
        $data = [
            'title' => 'Consultation',
            'handle' => 'consultation',
            'duration_minutes' => 45,
            'price' => '19.95',
            'currency' => 'EUR',
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 5,
            'min_notice_minutes' => 0,
            'max_days_ahead' => 30,
            'cancel_cutoff_hours' => 24,
            'requires_confirmation' => true,
            'location_type' => 'link',
            'active' => true,
            'coaching_mode' => 'track',
            'coaching_session_type_id' => 17,
            'questions' => [
                ['_id' => 'form-row', 'handle' => 'topic', 'label' => 'Topic', 'type' => 'select', 'required' => true, 'options' => ['One', 'Two']],
            ],
        ];
        $this->postJson('/cp/booking/event-types', $data)->assertOk();
        $type = EventType::query()->sole();
        $this->assertSame(1995, $type->price_cents);
        $this->assertSame('track', $type->getAttribute('coaching_mode'));
        $this->assertSame(17, $type->getAttribute('coaching_session_type_id'));
        // assertEquals: MySQL ordnet die Schluessel einer JSON-Spalte neu.
        $this->assertEquals([['handle' => 'topic', 'label' => 'Topic', 'type' => 'select', 'required' => true, 'options' => ['One', 'Two']]], $type->questions);
        $this->getJson("/cp/booking/event-types/{$type->id}/edit")->assertOk()->assertJsonPath('values.price', '19.95');
        $this->getJson('/cp/booking/event-types')
            ->assertJsonPath('data.0.snippet', '{{ booking:picker type="consultation" }}')
            // The embed snippet names the view parameter (calendar is the default, list the alternative).
            ->assertJsonPath('data.0.embed_snippet', fn (string $snippet) => str_contains($snippet, '<div data-statamic-booking="consultation" data-view="calendar"></div>')
                && str_contains($snippet, '/native/assets/embed.js'))
            ->assertJsonPath('data.0.actions.0.handle', DeleteEventType::handle())
            ->assertJsonPath('data.0.actions.0.confirm', true)
            ->assertJsonPath('data.0.actions.0.icon', 'trash')
            ->assertJsonPath('data.0.actions.0.dangerous', true);
        $data['price'] = '22.30';
        $data['active'] = false;
        $this->patchJson("/cp/booking/event-types/{$type->id}", $data)->assertOk();
        $this->assertSame(2230, $type->refresh()->price_cents);
        $this->assertFalse($type->active);
    }

    public function test_replacing_availability_preserves_history_and_validates_ranges(): void
    {
        $this->signIn('manage booking setup');
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        Schedule::current()->update(['weekly' => [
            'sun' => [['09:00', '10:00']],
            'wed' => [['08:00', '10:00']],
            'mon' => [['14:00', '16:00'], ['09:00', '11:00']],
        ]]);
        $past = Override::create(['date' => '2026-12-07', 'ranges' => []]);
        Override::create(['date' => '2026-12-10', 'ranges' => []]);
        $pastBlock = Block::create(['starts_at' => '2026-12-07T10:00:00Z', 'ends_at' => '2026-12-07T12:00:00Z']);
        Block::create(['starts_at' => '2026-12-10T10:00:00Z', 'ends_at' => '2026-12-10T12:00:00Z']);
        $data = [
            'timezone' => 'Europe/Berlin',
            'weekly' => [['day' => 'mon', 'from' => '09:00', 'to' => '11:00']],
            'overrides' => [
                ['date' => '2026-12-11', 'whole_day_blocked' => false, 'from' => '10:00', 'to' => '12:00', 'note' => 'December'],
                ['date' => '2026-12-11', 'whole_day_blocked' => false, 'from' => '14:00', 'to' => '15:00', 'note' => 'December'],
                ['date' => '2026-12-12', 'whole_day_blocked' => true, 'from' => 'invalid', 'to' => 'invalid'],
            ],
            'blocks' => [['from' => '2026-12-11T13:00:00.000Z', 'to' => '2026-12-11T14:00:00.000Z']],
        ];
        $form = $this->getJson('/cp/booking/availability')->assertOk()
            ->assertJsonCount(1, 'values.overrides')->assertJsonCount(1, 'values.blocks')
            ->assertJsonPath('values.overrides.0.whole_day_blocked', true);
        $this->assertSame(['mon', 'mon', 'wed', 'sun'], array_column($form->json('values.weekly'), 'day'));
        $this->assertSame(['09:00', '14:00', '08:00', '09:00'], array_column($form->json('values.weekly'), 'from'));
        $invalid = $data;
        $invalid['weekly'][0]['to'] = '09:00';
        $this->patchJson('/cp/booking/availability', $invalid)->assertUnprocessable()->assertJsonValidationErrors('weekly.0.to');
        $invalid['weekly'][0]['to'] = '9:30';
        $this->patchJson('/cp/booking/availability', $invalid)->assertUnprocessable()->assertJsonValidationErrors('weekly.0.to');
        $invalid = $data;
        $invalid['overrides'][2]['whole_day_blocked'] = false;
        $this->patchJson('/cp/booking/availability', $invalid)->assertUnprocessable()->assertJsonValidationErrors('overrides.2.from');
        $invalid = $data;
        $invalid['blocks'][0]['to'] = '2026-12-11T12:59:00.000Z';
        $this->patchJson('/cp/booking/availability', $invalid)->assertUnprocessable()->assertJsonValidationErrors('blocks.0.to');
        $this->patchJson('/cp/booking/availability', $data)->assertOk();
        $this->assertSame(['mon' => [['09:00', '11:00']]], Schedule::current()->weekly);
        $this->assertSame([['10:00', '12:00'], ['14:00', '15:00']], Override::where('date', '2026-12-11')->sole()->ranges);
        $this->assertSame([], Override::where('date', '2026-12-12')->sole()->ranges);
        $this->getJson('/cp/booking/availability')
            ->assertJsonPath('values.overrides.0.whole_day_blocked', false)
            ->assertJsonPath('values.overrides.2.whole_day_blocked', true);
        $this->assertNotNull($past->fresh());
        $this->assertNotNull($pastBlock->fresh());
        $this->assertFalse(Override::where('date', '2026-12-10')->exists());
        $this->assertSame('2026-12-11T13:00:00+00:00', Block::query()->latest('starts_at')->firstOrFail()->starts_at->toIso8601String());
    }

    public function test_calendar_urls_are_write_only_and_refresh_uses_the_fetcher(): void
    {
        $this->signIn('manage booking setup');
        $secret = 'https://calendar.example.test/private-url-with-token.ics';
        $this->postJson('/cp/booking/calendars', ['label' => 'Private', 'url' => $secret, 'active' => true])->assertOk()->assertDontSee('private-url-with-token');
        $feed = Feed::query()->sole();
        $this->getJson('/cp/booking/calendars')->assertOk()->assertDontSee('private-url-with-token');
        $this->getJson("/cp/booking/calendars/{$feed->id}/edit")->assertOk()->assertDontSee('private-url-with-token');
        $this->get("/cp/booking/calendars/{$feed->id}/edit", ['X-Inertia' => 'true'])
            ->assertOk()->assertJsonPath('component', 'PublishForm')->assertDontSee('private-url-with-token');
        $this->from("/cp/booking/calendars/{$feed->id}/edit")
            ->patch("/cp/booking/calendars/{$feed->id}", ['label' => '', 'url' => $secret])
            ->assertRedirect()->assertSessionHasErrors('label')->assertSessionMissing('_old_input.url');
        $this->patchJson("/cp/booking/calendars/{$feed->id}", ['label' => 'Renamed', 'url' => '', 'active' => true])->assertOk();
        $this->assertSame($secret, $feed->refresh()->url);
        $this->assertSame('Renamed', $feed->label);
        $feed->update(['last_error' => $secret]);
        $this->getJson('/cp/booking/calendars')->assertJsonPath('data.0.error', true)->assertDontSee('private-url-with-token');

        $this->mock(FeedFetcher::class)->shouldReceive('refresh')->once()->withArgs(function (Feed $selected) use ($feed) {
            $selected->update(['last_error' => null, 'fetched_at' => now()]);

            return $selected->is($feed);
        });
        $this->postJson('/cp/booking/calendars/actions', ['action' => RefreshCalendarFeed::handle(), 'selections' => [$feed->id]])
            ->assertOk()->assertJsonPath('success', true)->assertDontSee('private-url-with-token');
    }

    public function test_saving_an_active_calendar_that_would_block_fetches_it_right_away(): void
    {
        $this->signIn('manage booking setup');
        $this->mock(FeedFetcher::class)->shouldReceive('refresh')->once()->andReturnUsing(function (Feed $feed) {
            $feed->update(['fetched_at' => now()]);

            return true;
        });

        $this->postJson('/cp/booking/calendars', ['label' => 'A', 'url' => 'https://calendar.example.test/a.ics', 'active' => true])->assertOk();
        $feed = Feed::query()->sole();
        $this->assertNotNull($feed->fetched_at);

        // Healthy now: renaming does not fetch again (once() above).
        $this->patchJson("/cp/booking/calendars/{$feed->id}", ['label' => 'B', 'url' => '', 'active' => true])->assertOk();
        // Inactive feeds never block, so saving one does not fetch either.
        $this->postJson('/cp/booking/calendars', ['label' => 'C', 'url' => 'https://calendar.example.test/c.ics', 'active' => false])->assertOk();
    }

    public function test_calendar_deletion_requires_setup_permission(): void
    {
        $feed = Feed::create(['label' => 'Calendar', 'url' => 'https://calendar.example.test/private.ics']);
        $path = '/cp/booking/calendars/actions';
        $request = ['action' => DeleteCalendarFeed::handle(), 'selections' => [$feed->id]];

        $this->signIn();
        $this->postJson($path, $request)->assertForbidden();
        $this->assertNotNull($feed->fresh());

        $this->signIn('manage booking setup');
        $actions = collect($this->getJson('/cp/booking/calendars')->assertOk()->json('data.0.actions'))->keyBy('handle');
        $this->assertSame('sync', $actions[RefreshCalendarFeed::handle()]['icon']);
        $delete = $actions[DeleteCalendarFeed::handle()];
        $this->assertSame('trash', $delete['icon']);
        $this->assertTrue($delete['dangerous']);
        $this->assertTrue($delete['confirm']);

        $this->postJson($path, $request)->assertOk()->assertJsonPath('success', true);
        $this->assertNull($feed->fresh());
    }

    public function test_a_type_with_bookings_cannot_be_deleted(): void
    {
        $this->signIn('manage booking setup');
        $type = EventType::create(['handle' => 'test', 'title' => 'Test', 'duration_minutes' => 30]);
        $booking = $this->booking($type, Booking::STATUS_BOOKED);
        $request = ['action' => DeleteEventType::handle(), 'selections' => [$type->id]];
        $this->postJson('/cp/booking/event-types/actions', $request)->assertOk()
            ->assertJsonPath('success', false)->assertJsonPath('message', __('statamic-booking::cp.event_type_has_bookings'));
        $this->assertNotNull($type->fresh());
        $booking->delete();
        $this->postJson('/cp/booking/event-types/actions', $request)->assertOk()->assertJsonPath('success', true);
        $this->assertNull($type->fresh());
    }

    public function test_booking_actions_require_both_permissions_and_change_only_native_bookings(): void
    {
        Event::fake([BookingMade::class, BookingCancelled::class]);
        Mail::fake();
        $type = EventType::create(['handle' => 'test', 'title' => 'Test', 'duration_minutes' => 30, 'cancel_cutoff_hours' => 24]);
        $confirm = $this->booking($type, Booking::STATUS_REQUESTED);
        $reject = $this->booking($type, Booking::STATUS_REQUESTED);
        $confirm->update(['meta' => ['payment_id' => 17]]);
        $reject->update(['meta' => ['payment_id' => 18]]);
        $path = '/cp/booking/bookings/actions';
        $request = ['action' => ConfirmBooking::handle(), 'selections' => [$confirm->id]];
        foreach (['access bookings utility', 'manage bookings'] as $permission) {
            $this->signIn($permission);
            $this->postJson($path, $request)->assertForbidden();
        }

        $this->signIn('access bookings utility', 'manage bookings');
        $this->postJson($path.'/list', ['selections' => [$confirm->id]])->assertOk()->assertJsonCount(2);
        $this->postJson($path, $request)->assertOk()->assertJsonPath('success', true);
        $this->assertSame(Booking::STATUS_BOOKED, $confirm->refresh()->status);
        $this->postJson($path, ['action' => RejectBooking::handle(), 'selections' => [$reject->id]])->assertOk()->assertJsonPath('success', true);
        $this->assertSame(Booking::STATUS_REJECTED, $reject->refresh()->status);
        $this->assertTrue($reject->meta['refund_due']);
        $this->postJson($path, ['action' => CancelBooking::handle(), 'selections' => [$confirm->id]])->assertOk()->assertJsonPath('success', true);
        $this->assertSame(Booking::STATUS_CANCELLED, $confirm->refresh()->status);
        $this->assertTrue($confirm->meta['refund_due']);
        Event::assertDispatchedTimes(BookingMade::class, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 2);
        Mail::assertQueued(BookingCancelledMail::class, 2);
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->bookingStatus === Booking::STATUS_CANCELLED && $mail->guestRefundDue);

        $external = $this->booking($type, Booking::STATUS_BOOKED);
        $external->update(['endpoint' => 'cal']);
        $this->postJson($path, ['action' => CancelBooking::handle(), 'selections' => [$external->id]])->assertForbidden();
    }

    private function booking(EventType $type, string $status): Booking
    {
        return Booking::create([
            'event_type_id' => $type->id,
            'endpoint' => 'native:test',
            'external_id' => uniqid(),
            'status' => $status,
            'duration_minutes' => 30,
            'scheduled_at' => now()->addHour(),
            'email' => 'guest@example.test',
            'name' => 'Guest',
        ]);
    }
}

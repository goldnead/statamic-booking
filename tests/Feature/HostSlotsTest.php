<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Availability\SlotFinder;
use Goldnead\StatamicBooking\Contracts\BusySource;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedBusySource;
use Goldnead\StatamicBooking\Native\IcsFeed;
use Goldnead\StatamicBooking\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Role;
use Statamic\Facades\User;

/**
 * W2-2: what blocks one host never blocks another. Two hosts, one Monday, the same hours.
 */
class HostSlotsTest extends TestCase
{
    private Host $anna;

    private Host $ben;

    private EventType $annaType;

    private EventType $benType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-03-02T08:00:00Z'));
        $this->anna = Host::default();
        $this->ben = Host::query()->create(['name' => 'Ben', 'email' => 'ben@example.com']);
        foreach ([$this->anna, $this->ben] as $host) {
            Schedule::forHost($host)->update(['timezone' => 'UTC', 'weekly' => ['mon' => [['10:00', '12:00']]]]);
        }

        $this->annaType = EventType::query()->create(['handle' => 'anna', 'title' => 'Anna', 'duration_minutes' => 60, 'host_id' => $this->anna->id]);
        $this->benType = EventType::query()->create(['handle' => 'ben', 'title' => 'Ben', 'duration_minutes' => 60, 'host_id' => $this->ben->id]);
    }

    #[Test]
    public function each_host_offers_the_hours_of_its_own_schedule(): void
    {
        Schedule::forHost($this->ben)->update(['weekly' => ['mon' => [['14:00', '16:00']]]]);

        $this->assertSame(['10:00', '11:00'], $this->starts($this->annaType));
        $this->assertSame(['14:00', '15:00'], $this->starts($this->benType));
    }

    #[Test]
    public function an_exception_day_of_one_host_leaves_the_other_alone(): void
    {
        Override::query()->create(['date' => '2026-03-09', 'ranges' => [], 'host_id' => $this->anna->id]);

        $this->assertSame([], $this->starts($this->annaType));
        $this->assertSame(['10:00', '11:00'], $this->starts($this->benType));
    }

    #[Test]
    public function a_block_and_a_booking_of_one_host_leave_the_other_alone(): void
    {
        Block::query()->create(['starts_at' => '2026-03-09 10:00:00', 'ends_at' => '2026-03-09 11:00:00', 'host_id' => $this->anna->id]);
        $this->booking($this->benType, '2026-03-09 11:00:00');

        $this->assertSame(['11:00'], $this->starts($this->annaType));
        $this->assertSame(['10:00'], $this->starts($this->benType));
    }

    #[Test]
    public function a_busy_source_that_knows_its_host_blocks_only_that_host(): void
    {
        Feed::query()->create([
            'label' => 'Anna privat', 'url' => 'https://calendar.example/anna', 'host_id' => $this->anna->id,
            'busy' => [['2026-03-09T10:00:00+00:00', '2026-03-09T11:00:00+00:00']], 'fetched_at' => now(),
        ]);
        $finder = new SlotFinder([new FeedBusySource]);

        $this->assertSame(['11:00'], $this->starts($this->annaType, $finder));
        $this->assertSame(['10:00', '11:00'], $this->starts($this->benType, $finder));
    }

    #[Test]
    public function a_busy_source_without_a_host_counts_for_everybody(): void
    {
        $source = new class implements BusySource
        {
            public function busy(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return [[CarbonImmutable::parse('2026-03-09T10:00:00Z'), CarbonImmutable::parse('2026-03-09T11:00:00Z')]];
            }
        };
        $finder = new SlotFinder([$source]);

        $this->assertSame(['11:00'], $this->starts($this->annaType, $finder));
        $this->assertSame(['11:00'], $this->starts($this->benType, $finder));
    }

    #[Test]
    public function an_inactive_host_offers_nothing(): void
    {
        $this->ben->update(['active' => false]);

        $this->assertSame(['10:00', '11:00'], $this->starts($this->annaType));
        $this->assertSame([], $this->starts($this->benType));
    }

    #[Test]
    public function an_event_type_without_a_host_belongs_to_the_default_host(): void
    {
        $type = EventType::query()->create(['handle' => 'frei', 'title' => 'Frei', 'duration_minutes' => 60]);
        $this->assertSame($this->anna->id, $type->host_id);
        $this->assertTrue($type->resolveHost()->is($this->anna));
        $this->assertSame(['10:00', '11:00'], $this->starts($type));
    }

    #[Test]
    public function the_subscription_feed_lists_only_the_appointments_of_its_host(): void
    {
        $this->booking($this->annaType, '2026-03-09 10:00:00');
        $this->booking($this->benType, '2026-03-09 11:00:00');

        $anna = app(IcsFeed::class)->render($this->anna);
        $ben = app(IcsFeed::class)->render($this->ben);

        $this->assertSame(1, substr_count($anna, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count($ben, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20260309T100000Z', $anna);
        $this->assertStringContainsString('DTSTART:20260309T110000Z', $ben);
    }

    #[Test]
    public function each_host_has_a_subscription_address_that_opens_its_own_feed_only(): void
    {
        $this->booking($this->annaType, '2026-03-09 10:00:00');
        $this->booking($this->benType, '2026-03-09 11:00:00');
        $annaToken = Schedule::forHost($this->anna)->ensureFeedToken();
        $benToken = Schedule::forHost($this->ben)->ensureFeedToken();

        $this->assertNotSame($annaToken, $benToken);
        $this->get(route('statamic-booking.feed', $annaToken))->assertOk()->assertSee('DTSTART:20260309T100000Z', false)->assertDontSee('DTSTART:20260309T110000Z', false);
        $this->get(route('statamic-booking.feed', $benToken))->assertOk()->assertSee('DTSTART:20260309T110000Z', false)->assertDontSee('DTSTART:20260309T100000Z', false);
        $this->get(route('statamic-booking.feed', str_repeat('x', 40)))->assertNotFound();
    }

    #[Test]
    public function the_availability_screen_saves_for_the_host_it_shows_and_leaves_the_others_alone(): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-test-'.uniqid())->addPermission('access cp')->addPermission('manage booking setup');
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
        Override::query()->create(['date' => '2026-03-16', 'ranges' => [], 'host_id' => $this->anna->id]);
        Block::query()->create(['starts_at' => '2026-03-16 08:00:00', 'ends_at' => '2026-03-16 09:00:00', 'host_id' => $this->anna->id]);

        // The form of Ben's page posts back to Ben's page.
        $form = $this->getJson('/cp/booking/availability?host='.$this->ben->id)->assertOk();
        $this->assertStringContainsString('host='.$this->ben->id, $form->json('submitUrl') ?? json_encode($form->json()));

        $this->patchJson('/cp/booking/availability?host='.$this->ben->id, [
            'timezone' => 'Asia/Tokyo',
            'weekly' => [['day' => 'tue', 'from' => '08:00', 'to' => '09:00']],
            'overrides' => [['date' => '2026-03-17', 'whole_day_blocked' => true]],
            'blocks' => [],
        ])->assertOk();

        $this->assertSame('Asia/Tokyo', Schedule::forHost($this->ben)->timezone);
        $this->assertSame([['08:00', '09:00']], Schedule::forHost($this->ben)->weekly['tue']);
        // Anna's hours, exception and block are untouched.
        $this->assertSame('UTC', Schedule::forHost($this->anna)->timezone);
        $this->assertSame([['10:00', '12:00']], Schedule::forHost($this->anna)->weekly['mon']);
        $this->assertSame(1, Override::query()->where('host_id', $this->anna->id)->count());
        $this->assertSame(1, Block::query()->where('host_id', $this->anna->id)->count());
        $this->assertSame(1, Override::query()->where('host_id', $this->ben->id)->count());
    }

    #[Test]
    public function the_guest_page_shows_days_in_the_zone_of_the_host_of_the_type(): void
    {
        Schedule::forHost($this->ben)->update(['timezone' => 'Asia/Tokyo', 'weekly' => ['mon' => [['09:00', '11:00']]]]);

        $this->getJson('/!/statamic-booking/native/ben/slots?from=2026-03-09&to=2026-03-09')->assertOk()
            ->assertJsonPath('timezone', 'Asia/Tokyo')
            ->assertJsonPath('slots.0.start', '2026-03-09T00:00:00Z');
        $this->getJson('/!/statamic-booking/native/anna/slots?from=2026-03-09&to=2026-03-09')->assertOk()
            ->assertJsonPath('timezone', 'UTC');
    }

    #[Test]
    public function a_subscription_token_without_a_host_opens_nothing(): void
    {
        $token = Schedule::forHost($this->ben)->ensureFeedToken();
        Schedule::forHost($this->ben)->newQuery()->where('host_id', $this->ben->id)->update(['host_id' => null]);

        $this->get(route('statamic-booking.feed', $token))->assertNotFound();
    }

    /** @return list<string> */
    private function starts(EventType $type, ?SlotFinder $finder = null): array
    {
        $day = CarbonImmutable::parse('2026-03-09');

        return array_map(
            fn (array $slot) => $slot['start']->format('H:i'),
            ($finder ?? new SlotFinder)->slots($type, $day, $day, CarbonImmutable::parse('2026-03-02T08:00:00Z')),
        );
    }

    private function booking(EventType $type, string $start): Booking
    {
        return Booking::query()->create([
            'endpoint' => 'native:'.$type->handle, 'external_id' => uniqid('b-'), 'status' => Booking::STATUS_BOOKED,
            'event_type_id' => $type->id, 'host_id' => $type->host_id, 'scheduled_at' => $start, 'duration_minutes' => 60,
            'name' => 'Gast', 'email' => 'gast@example.com',
        ]);
    }
}

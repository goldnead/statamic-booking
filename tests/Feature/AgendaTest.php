<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\StatamicBooking\Http\Resources\Cp\ListedBooking;
use Goldnead\StatamicBooking\Models\Block;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\Override;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\CP\Navigation\Nav as Navigation;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class AgendaTest extends TestCase
{
    private const PAGE = '/cp/booking/agenda';

    private Navigation $navigation;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // AddonTestCase replaces the navigation with a mock after boot.
        $app->booted(function () {
            $this->navigation = Nav::getFacadeRoot();
        });
    }

    private function signIn(): void
    {
        $this->actingAs(tap(User::make()->email('host@example.test')->makeSuper())->save());
    }

    #[Test]
    public function it_renders_the_agenda_with_its_navigation_entry(): void
    {
        $this->signIn();
        Nav::swap($this->navigation);

        $response = $this->getJson(self::PAGE.'?view=month&date=2027-01-14&cancelled=1', ['X-Inertia' => 'true']);
        $response->assertOk()
            ->assertJsonPath('component', 'statamic-booking::Agenda/Index')
            ->assertJsonPath('props.timezone', 'Europe/Berlin')
            ->assertJsonPath('props.view', 'month')
            ->assertJsonPath('props.date', '2027-01-14')
            ->assertJsonPath('props.cancelled', true)
            // The legend lists every status the package knows, in this order.
            ->assertJsonPath('props.statuses', Booking::statuses())
            ->assertJsonPath('props.eventsUrl', cp_route('booking.agenda.events'))
            ->assertJsonFragment(['display' => 'Calendar view'])
            ->assertJsonFragment(['url' => cp_route('booking.agenda')]);
    }

    #[Test]
    public function all_routes_require_permission(): void
    {
        $role = tap(Role::make('only-cp')->addPermission('access cp'))->save();
        $this->actingAs(tap(User::make()->email('viewer@example.test')->assignRole($role))->save());

        foreach (['', '/events', '/bookings/1'] as $path) {
            $this->getJson(self::PAGE.$path)->assertForbidden();
        }
    }

    #[Test]
    public function the_range_is_validated_and_at_most_42_days_inclusive(): void
    {
        $this->signIn();

        foreach ([
            'from=nope&to=2027-02-11',
            'from=2027-02-30&to=2027-03-01',
            'from=2027-01-02&to=2027-01-01',
            'from=2027-01-01&to=2027-02-12',
            'from=2027-01-01',
        ] as $query) {
            $this->getJson(self::PAGE.'/events?'.$query)->assertUnprocessable();
        }

        $this->getJson(self::PAGE.'/events?from=2027-01-01&to=2027-02-11')->assertOk();
    }

    #[Test]
    public function bookings_use_local_day_boundaries_and_keep_email_in_the_detail(): void
    {
        $this->signIn();
        $booking = $this->booking('2027-03-27T23:00:00Z');
        $this->booking('2027-03-27T22:29:59Z');
        $this->booking('2027-03-27T22:45:00Z');
        $this->booking('2027-03-28T22:00:00Z');

        foreach (Booking::statuses() as $status) {
            if ($status !== Booking::STATUS_BOOKED) {
                $this->booking('2027-03-28T10:00:00Z', $status);
            }
        }

        $url = self::PAGE.'/events?from=2027-03-28&to=2027-03-28';
        $this->getJson($url)->assertOk()
            ->assertJsonCount(4, 'bookings')
            ->assertJsonPath('bookings.1.start', '2027-03-28T00:00:00+01:00')
            ->assertJsonMissingPath('bookings.1.email')
            ->assertDontSee('guest@example.test')
            ->assertJsonMissing(['status' => Booking::STATUS_CANCELLED]);
        $this->getJson($url.'&cancelled=1')->assertOk()
            ->assertJsonCount(8, 'bookings')
            ->assertJsonFragment(['status' => Booking::STATUS_CANCELLED]);

        $this->getJson(self::PAGE.'/bookings/'.$booking->id)->assertOk()
            ->assertJsonPath('email', 'guest@example.test')
            ->assertJsonPath('answers.topic', '<b>Test</b>')
            ->assertJsonPath('timezone', 'America/New_York');
    }

    #[Test]
    public function the_join_link_is_only_in_the_single_booking_never_in_lists(): void
    {
        $this->signIn();
        $booking = $this->booking('2027-03-29T10:00:00Z');
        $booking->update(['meeting_url' => 'https://meet.example.test/secret-room']);

        $list = $this->getJson(self::PAGE.'/events?from=2027-03-29&to=2027-03-29')->assertOk()
            ->assertJsonCount(1, 'bookings')
            ->assertJsonMissingPath('bookings.0.meeting_url')
            ->assertDontSee('secret-room');
        $this->assertStringNotContainsString('secret-room', $list->getContent());

        $this->getJson(self::PAGE.'/bookings/'.$booking->id)->assertOk()
            ->assertJsonPath('meeting_url', 'https://meet.example.test/secret-room')
            ->assertJsonPath('location', 'https://meet.example.test/secret-room');

        $row = (new ListedBooking($booking->fresh()))->toArray(request());
        $this->assertArrayNotHasKey('meeting_url', $row);
    }

    #[Test]
    public function weekly_windows_and_overrides_follow_the_hosts_clock_change(): void
    {
        $this->signIn();
        Schedule::current()->update(['weekly' => [
            'fri' => [['09:00', '11:00']],
            'sat' => [['09:00', '11:00']],
            'sun' => [['01:00', '04:00']],
            'mon' => [['09:00', '11:00']],
        ]]);
        Override::create(['date' => '2027-03-27', 'ranges' => [], 'note' => 'Closed']);
        Override::create(['date' => '2027-03-29', 'ranges' => [['14:00', '16:00']]]);
        Block::create(['starts_at' => '2027-03-28T00:30:00Z', 'ends_at' => '2027-03-28T01:30:00Z', 'note' => 'Busy']);

        $this->getJson(self::PAGE.'/events?from=2027-03-26&to=2027-03-29')->assertOk()
            ->assertJsonPath('windows.2027-03-26.0.start', '2027-03-26T09:00:00+01:00')
            ->assertJsonPath('windows.2027-03-27', [])
            ->assertJsonPath('windows.2027-03-28.0.start', '2027-03-28T01:00:00+01:00')
            ->assertJsonPath('windows.2027-03-28.0.end', '2027-03-28T04:00:00+02:00')
            ->assertJsonPath('windows.2027-03-29.0.start', '2027-03-29T14:00:00+02:00')
            ->assertJsonPath('overrides.0.closed', true)
            ->assertJsonPath('overrides.0.note', 'Closed')
            ->assertJsonPath('overrides.1.ranges.0.end', '2027-03-29T16:00:00+02:00')
            ->assertJsonPath('blocks.0.start', '2027-03-28T01:30:00+01:00')
            ->assertJsonPath('blocks.0.end', '2027-03-28T03:30:00+02:00')
            ->assertJsonPath('blocks.0.note', 'Busy');
    }

    private function booking(string $start, string $status = Booking::STATUS_BOOKED): Booking
    {
        return Booking::create([
            'endpoint' => 'consulting',
            'external_id' => uniqid(),
            'status' => $status,
            'scheduled_at' => $start,
            'duration_minutes' => 30,
            'name' => 'Guest',
            'email' => 'guest@example.test',
            'timezone' => 'America/New_York',
            'meta' => ['answers' => ['topic' => '<b>Test</b>']],
        ]);
    }
}

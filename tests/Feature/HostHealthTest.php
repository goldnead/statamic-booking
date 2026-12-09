<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Contracts\BlockingBusySource;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\Host;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedAlert;
use Goldnead\StatamicBooking\Native\Feeds\FeedHealth;
use Goldnead\StatamicBooking\Native\Google\GoogleAlert;
use Goldnead\StatamicBooking\Native\Google\GoogleClient;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;

/**
 * An unhealthy calendar closes the slots of its own host and tells its own host, nobody else. Before, one broken calendar
 * showed "booking is unavailable" on every host's page and mailed the site address once for all.
 */
class HostHealthTest extends TestCase
{
    private Host $anna;

    private Host $ben;

    private EventType $annaType;

    private EventType $benType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config([
            'statamic-booking.native.host_email' => 'host@example.com',
            'statamic-booking.native.google.client_id' => 'client-id.apps.googleusercontent.com',
            'statamic-booking.native.google.client_secret' => 'client-secret',
        ]);
        Mail::fake();

        $this->anna = Host::default();
        $this->ben = Host::query()->create(['name' => 'Ben', 'email' => 'ben@example.com']);
        // Both are free on Tuesdays; a healthy calendar of Ben's therefore leaves slots, a broken one of Anna's takes hers.
        foreach ([$this->anna, $this->ben] as $host) {
            Schedule::forHost($host)->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '13:00']]]]);
        }
        $this->annaType = EventType::query()->create(['handle' => 'anna', 'title' => 'Beratung', 'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'host_id' => $this->anna->id]);
        $this->benType = EventType::query()->create(['handle' => 'ben', 'title' => 'Beratung', 'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'host_id' => $this->ben->id]);
    }

    /** A Google account of a host whose one calendar is read for busy times; `$healthy` false: it never loaded. */
    private function google(Host $host, bool $healthy): GoogleCalendarEntry
    {
        $account = GoogleConnection::create([
            'email' => strtolower($host->name).'@example.com', 'host_id' => $host->id,
            'access_token' => 'ya29.access', 'access_expires_at' => now()->addHour(), 'refresh_token' => '1//refresh',
            'scope' => GoogleClient::SCOPE_FREEBUSY.' '.GoogleClient::SCOPE_EVENTS.' '.GoogleClient::SCOPE_CALENDAR_LIST,
            'connected_at' => now(),
        ]);

        return GoogleCalendarEntry::create([
            'google_id' => $account->id, 'calendar_id' => strtolower($host->name), 'summary' => $host->name, 'is_primary' => true,
            'writable' => true, 'read_busy' => true, 'is_target' => false, 'fetched_at' => $healthy ? now() : null, 'busy' => [],
        ]);
    }

    #[Test]
    public function a_broken_calendar_only_blocks_its_own_host(): void
    {
        $this->google($this->anna, healthy: false);
        $this->google($this->ben, healthy: true);

        $this->assertTrue(FeedHealth::anyBlocking(), 'anywhere on the site');
        $this->assertTrue(FeedHealth::anyBlocking(host: $this->anna));
        $this->assertFalse(FeedHealth::anyBlocking(host: $this->ben));
        $this->assertTrue(FeedHealth::blockingFor($this->annaType));
        $this->assertFalse(FeedHealth::blockingFor($this->benType));
    }

    #[Test]
    public function the_picker_of_a_healthy_host_does_not_say_unavailable_while_another_hosts_calendar_is_broken(): void
    {
        $this->google($this->anna, healthy: false);
        $this->google($this->ben, healthy: true);
        // Ben has nothing free this week: an empty answer, and not because of a calendar.
        Schedule::forHost($this->ben)->update(['weekly' => []]);
        $range = '?from=2026-12-07&to=2026-12-13';

        $this->getJson('/!/statamic-booking/native/anna/slots'.$range)->assertOk()->assertJsonPath('slots', [])->assertJsonPath('unavailable', true);
        $this->getJson('/!/statamic-booking/native/ben/slots'.$range)->assertOk()->assertJsonPath('slots', [])->assertJsonPath('unavailable', false);
        $this->getJson('/!/statamic-booking/native/ben/days?month=2026-12')->assertOk()->assertJsonPath('unavailable', false);
        $this->getJson('/!/statamic-booking/native/anna/days?month=2026-12')->assertOk()->assertJsonPath('unavailable', true);
    }

    #[Test]
    public function a_collective_type_is_closed_by_the_calendar_of_a_required_host_but_not_by_an_optional_one(): void
    {
        $this->google($this->anna, healthy: false);
        $type = EventType::query()->create(['handle' => 'beide', 'title' => 'Gemeinsam', 'kind' => EventType::KIND_COLLECTIVE, 'duration_minutes' => 60, 'host_id' => $this->ben->id]);

        $type->hosts()->sync([$this->ben->id => ['required' => true], $this->anna->id => ['required' => false]]);
        $this->assertFalse(FeedHealth::blockingFor($type->fresh()), 'an optional host that is broken only drops out of a booking');

        $type->hosts()->sync([$this->ben->id => ['required' => true], $this->anna->id => ['required' => true]]);
        $this->assertTrue(FeedHealth::blockingFor($type->fresh()));
    }

    #[Test]
    public function a_calendar_feed_blocks_the_host_it_belongs_to(): void
    {
        Feed::create(['host_id' => $this->anna->id, 'label' => 'Anna privat', 'url' => 'https://calendar.example/anna.ics', 'active' => true, 'fetched_at' => null]);

        $this->assertTrue(FeedHealth::blockingFor($this->annaType));
        $this->assertFalse(FeedHealth::blockingFor($this->benType));
    }

    #[Test]
    public function a_source_that_does_not_say_whose_calendar_it_reads_still_closes_every_host(): void
    {
        $source = new class implements BlockingBusySource
        {
            public function busy(CarbonImmutable $from, CarbonImmutable $to): array
            {
                return [];
            }

            public function blocking(?CarbonImmutable $now = null): bool
            {
                return true;
            }
        };
        $this->app->instance('test-source', $source);
        $this->app->tag(['test-source'], 'statamic-booking.busy-sources');

        $this->assertTrue(FeedHealth::blockingFor($this->benType));
        $this->assertTrue(FeedHealth::blockingFor($this->annaType));
    }

    #[Test]
    public function each_host_is_told_once_about_its_own_accounts_at_its_own_address(): void
    {
        $anna = $this->google($this->anna, healthy: false);
        $ben = $this->google($this->ben, healthy: true);

        app(GoogleAlert::class)->check();
        app(GoogleAlert::class)->check();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->hasTo('host@example.com') && ! $mail->hasTo('ben@example.com')
            && str_starts_with($mail->label, 'Google Calendar ('), 'two hosts: the mail says whose account it is');

        // Ben's calendar breaks later: he is told, at his own address, and Anna is not told again.
        $ben->update(['fetched_at' => null]);
        app(GoogleAlert::class)->check();
        app(GoogleAlert::class)->check();

        Mail::assertQueuedCount(2);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->hasTo('ben@example.com') && str_contains($mail->label, 'Ben'));

        // Anna's heals and breaks again: a new episode, a new mail.
        $anna->update(['fetched_at' => now()]);
        app(GoogleAlert::class)->check();
        $anna->update(['fetched_at' => null]);
        app(GoogleAlert::class)->check();

        Mail::assertQueuedCount(3);
    }

    #[Test]
    public function the_feed_mail_goes_to_the_host_the_feed_belongs_to(): void
    {
        Feed::create(['host_id' => $this->ben->id, 'label' => 'Ben privat', 'url' => 'https://calendar.example/ben.ics', 'active' => true, 'fetched_at' => null]);

        app(FeedAlert::class)->check();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, fn (FeedBlockedMail $mail) => $mail->hasTo('ben@example.com') && ! $mail->hasTo('host@example.com'));
    }
}

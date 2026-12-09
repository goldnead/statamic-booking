<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Feed;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\Feeds\FeedBusySource;
use Goldnead\StatamicBooking\Native\Feeds\HostResolver;
use Goldnead\StatamicBooking\Native\Mail\FeedBlockedMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\Antlers;

/**
 * A booking that is blocked because a calendar feed does not load must not be silent:
 * the guest gets an honest message and the host gets one mail per episode.
 */
class FeedUnavailableTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private const URL = 'https://calendar.example/private.ics?secret=token';

    private const DE = 'Online-Buchung ist gerade nicht möglich. Bitte versuch es später noch einmal.';

    private const EN = "Online booking isn't available right now. Please try again later.";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        Schedule::current()->update(['weekly' => ['mon' => [['10:00', '11:00']]]]);
        EventType::create(['handle' => 'intro', 'title' => 'Introduction', 'duration_minutes' => 30]);
        config(['statamic-booking.native.host_email' => 'host@example.com']);
        Http::preventStrayRequests();
        $this->app->bind(HostResolver::class, fn () => new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
    }

    public function test_the_picker_says_online_booking_is_unavailable_while_a_feed_blocks(): void
    {
        $this->feed();

        $de = $this->render('de-DE');
        $this->assertStringContainsString(self::DE, $de);
        $this->assertStringContainsString('<p>'.self::DE.'</p>', $de);
        $this->assertStringContainsString('data-empty="'.self::DE.'"', $de);
        $this->assertStringContainsString('data-unavailable="'.self::DE.'"', $de);
        $this->assertStringNotContainsString('In den nächsten 7 Tagen', $de);
        $this->assertStringNotContainsString('type="radio"', $de);

        $this->assertStringContainsString(e(self::EN), $this->render('en-US'));
    }

    public function test_a_healthy_feed_without_slots_still_says_there_are_no_appointments(): void
    {
        $this->feed(['fetched_at' => now(), 'busy' => []]);
        Schedule::current()->update(['weekly' => []]);

        $html = $this->render('de-DE');

        $this->assertStringContainsString('In den nächsten 7 Tagen sind keine Termine frei.', $html);
        $this->assertStringNotContainsString(self::DE.'</p>', $html);
        $this->assertStringContainsString('data-empty="In den nächsten 7 Tagen sind keine Termine frei."', $html);
    }

    public function test_the_ignore_policy_never_shows_the_unavailable_message(): void
    {
        $this->feed();
        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);

        $html = $this->render('de-DE');

        $this->assertStringContainsString('name="start" value="2026-12-07T09:00:00Z"', $html);
        $this->assertStringNotContainsString('data-empty="'.self::DE, $html);
    }

    public function test_the_slots_endpoint_reports_unavailable(): void
    {
        $feed = $this->feed();

        $this->getJson(self::PREFIX.'intro/slots?from=2026-12-07&to=2026-12-13')
            ->assertOk()->assertJson(['slots' => [], 'unavailable' => true]);

        $feed->update(['fetched_at' => now(), 'busy' => []]);
        $this->getJson(self::PREFIX.'intro/slots?from=2026-12-07&to=2026-12-13')
            ->assertOk()->assertJson(['unavailable' => false])->assertJsonCount(2, 'slots');

        Schedule::current()->update(['weekly' => []]);
        $this->getJson(self::PREFIX.'intro/slots?from=2026-12-07&to=2026-12-13')
            ->assertOk()->assertJson(['slots' => [], 'unavailable' => false]);
    }

    public function test_booking_while_a_feed_blocks_is_a_409_with_the_unavailable_message(): void
    {
        $this->feed();

        $this->postJson(self::PREFIX.'intro/book', $this->guest())
            ->assertStatus(409)->assertExactJson(['message' => __('statamic-booking::native.picker_unavailable')]);
        $this->assertSame(self::DE, __('statamic-booking::native.picker_unavailable', [], 'de'));
        $this->assertSame(self::EN, __('statamic-booking::native.picker_unavailable', [], 'en'));
    }

    public function test_a_taken_slot_with_healthy_feeds_stays_slot_taken(): void
    {
        $this->feed(['fetched_at' => now(), 'busy' => []]);

        $this->postJson(self::PREFIX.'intro/book', ['start' => '2026-12-07T12:00:00Z'] + $this->guest())
            ->assertStatus(409)->assertExactJson(['message' => __('statamic-booking::native.slot_taken')]);
    }

    public function test_the_host_gets_exactly_one_mail_per_episode(): void
    {
        Mail::fake();
        app()->setLocale('de');
        $feed = $this->feed(['label' => 'Privat [x](https://evil.test)']);
        $online = false;
        Http::fake(function () use (&$online) {
            return $online
                ? Http::response("BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//t//EN\nEND:VCALENDAR\n")
                : Http::response('', 500);
        });

        $this->artisan('statamic:booking:feeds')->assertFailed();
        $this->artisan('statamic:booking:feeds')->assertFailed();
        $this->travel(10)->minutes();
        $this->artisan('statamic:booking:feeds')->assertFailed();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(FeedBlockedMail::class, function (FeedBlockedMail $mail) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo('host@example.com'));
            $mail->assertHasSubject('Online-Buchung gesperrt: Kalender Privat [x]([redacted] lädt nicht');
            $this->assertStringContainsString('Calendar request returned HTTP 500.', $html);
            $this->assertStringContainsString('calendars', $html);
            $this->assertStringNotContainsString('secret=token', $html);
            $this->assertStringNotContainsString('calendar.example', $html);
            $this->assertStringNotContainsString('](https://evil.test)', $html);

            return true;
        });

        // The calendar recovers, then breaks again: a new episode, a new mail.
        $online = true;
        $this->artisan('statamic:booking:feeds')->assertSuccessful();
        $this->assertNotNull($feed->fresh()->fetched_at);
        Mail::assertQueuedCount(1);

        $this->travel(7)->hours();
        $online = false;
        $this->artisan('statamic:booking:feeds')->assertFailed();
        $this->artisan('statamic:booking:feeds')->assertFailed();

        Mail::assertQueuedCount(2);
    }

    public function test_no_mail_under_the_ignore_policy_or_for_a_healthy_or_inactive_feed(): void
    {
        Mail::fake();
        config(['statamic-booking.native.feeds.when_unhealthy' => 'ignore']);
        $this->feed();
        Http::fake(['calendar.example/*' => Http::response('', 500)]);
        $this->artisan('statamic:booking:feeds')->assertFailed();

        config(['statamic-booking.native.feeds.when_unhealthy' => 'block']);
        Feed::query()->update(['active' => false]);
        $this->artisan('statamic:booking:feeds')->assertSuccessful();

        Feed::query()->update(['active' => true, 'fetched_at' => now(), 'busy' => []]);
        Http::fake(['calendar.example/*' => Http::response('', 500)]);
        $this->artisan('statamic:booking:feeds')->assertFailed();

        Mail::assertNothingQueued();
    }

    public function test_without_a_host_email_the_block_is_logged_as_an_error_and_mailed_once_it_is_set(): void
    {
        Mail::fake();
        config(['statamic-booking.native.host_email' => '']);
        $this->feed();
        Http::fake(['calendar.example/*' => Http::response('', 500)]);
        Log::spy();

        $this->artisan('statamic:booking:feeds')->assertFailed();

        Mail::assertNothingQueued();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'host_email'))->once();

        config(['statamic-booking.native.host_email' => 'host@example.com']);
        $this->artisan('statamic:booking:feeds')->assertFailed();
        Mail::assertQueuedCount(1);
    }

    public function test_an_unhealthy_feed_is_logged_once_per_hour_however_often_slots_are_asked_for(): void
    {
        $first = $this->feed();
        $second = $this->feed(['label' => 'Other calendar']);
        Log::spy();

        $from = CarbonImmutable::parse('2026-12-07T00:00:00Z');
        $source = new FeedBusySource;
        $source->busy($from, $from->addDays(7));
        $source->busy($from, $from->addDays(7));
        $source->busy($from, $from->addDays(7));

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['feed_id'] === $first->id)->once();
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['feed_id'] === $second->id)->once();

        $this->travel(61)->minutes();
        $source->busy($from, $from->addDays(7));

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['feed_id'] === $first->id)->twice();
    }

    private function render(string $locale): string
    {
        return (string) Antlers::parse('{{ booking:picker type="intro" locale="'.$locale.'" days="7" }}', [], true);
    }

    /** @return array<string, mixed> */
    private function guest(): array
    {
        return ['start' => '2026-12-07T09:00:00Z', 'name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin'];
    }

    /** @param array<string, mixed> $attributes */
    private function feed(array $attributes = []): Feed
    {
        return Feed::query()->create($attributes + ['label' => 'Personal calendar', 'url' => self::URL]);
    }
}

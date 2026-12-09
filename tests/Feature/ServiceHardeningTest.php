<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Contracts\SenderIdentityResolver;
use Goldnead\BrandContext\Sending\SenderIdentity;
use Goldnead\StatamicBooking\Http\Resources\Cp\ListedBooking;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\GuestValidation;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Native\TooManyOpenBookingsException;
use Goldnead\StatamicBooking\Support\MailText;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Statamic\Facades\Role;
use Statamic\Facades\User;

class ServiceHardeningTest extends TestCase
{
    private const PREFIX = '/!/statamic-booking/native/';

    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin'];

    private EventType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com', 'app.url' => 'http://localhost']);
        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung', 'title' => 'Erstgespraech', 'duration_minutes' => 30,
            'min_notice_minutes' => 60, 'slot_interval_minutes' => 15, 'reminder_minutes_before' => 60,
        ]);
    }

    private function booking(array $attributes = []): Booking
    {
        return Booking::query()->create($attributes + [
            'endpoint' => 'native:beratung',
            'external_id' => (string) Str::uuid(),
            'event_type_id' => $this->type->id,
            'scheduled_at' => CarbonImmutable::parse('2026-12-07T08:30:00Z'),
            'duration_minutes' => 30,
            'status' => Booking::STATUS_BOOKED,
            'name' => 'Guest',
            'email' => 'guest@example.com',
            'timezone' => 'Europe/Berlin',
        ]);
    }

    private function signIn(string ...$permissions): void
    {
        config()->set('statamic.editions.pro', true);
        $role = Role::make('booking-hardening-'.uniqid())->addPermission('access cp');
        foreach ($permissions as $permission) {
            $role->addPermission($permission);
        }
        $role->save();
        $user = User::make()->email(uniqid().'@example.test')->assignRole($role);
        $user->save();
        $this->actingAs($user);
    }

    private function refuseSender(): void
    {
        $this->app->bind(SenderIdentityResolver::class, fn () => new class implements SenderIdentityResolver
        {
            public function resolve(?int $brandId): SenderIdentity
            {
                return SenderIdentity::refusing('statamic-booking: sender refused.');
            }
        });
    }

    private function throwingMailer(): void
    {
        $this->mock(BookingMailer::class, function ($mock): void {
            $mock->shouldReceive('queue')->andThrow(new RuntimeException('smtp down'));
        });
    }

    // 1. Reminders

    public function test_refused_reminder_gives_the_claim_back_and_fails_the_run(): void
    {
        Mail::fake();
        Log::spy();
        $this->refuseSender();
        $booking = $this->booking();

        $this->artisan('statamic:booking:reminders')
            ->expectsOutputToContain('1 due, 0 sent, 1 failed')
            ->assertFailed();

        $this->assertNull($booking->fresh()->reminder_sent_at);
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['booking_external_id'] === $booking->external_id
            && $context['mail'] === 'BookingReminderMail')->once();
        Mail::assertNothingQueued();
    }

    public function test_throwing_reminder_is_reported_and_the_run_continues(): void
    {
        Exceptions::fake();
        $first = $this->booking();
        $second = $this->booking(['email' => 'second@example.com']);
        $calls = 0;
        $this->mock(BookingMailer::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('queue')->andReturnUsing(function () use (&$calls): bool {
                if ($calls++ === 0) {
                    throw new RuntimeException('smtp down');
                }

                return true;
            });
        });

        $this->artisan('statamic:booking:reminders')
            ->expectsOutputToContain('2 due, 1 sent, 1 failed')
            ->assertFailed();

        Exceptions::assertReported(RuntimeException::class);
        $this->assertNull($first->fresh()->reminder_sent_at);
        $this->assertNotNull($second->fresh()->reminder_sent_at);
    }

    public function test_successful_reminders_report_counts_and_succeed(): void
    {
        Mail::fake();
        $booking = $this->booking();

        $this->artisan('statamic:booking:reminders')->expectsOutputToContain('1 due, 1 sent, 0 failed')->assertSuccessful();

        $this->assertNotNull($booking->fresh()->reminder_sent_at);
    }

    // 2. Holds

    public function test_release_command_continues_after_a_failing_booking(): void
    {
        Exceptions::fake();
        $bad = $this->booking(['status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-07T07:00:00Z']);
        $good = $this->booking(['status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-07T07:00:00Z']);
        $this->partialMock(BookingService::class, function ($mock) use ($bad): void {
            $mock->shouldReceive('releaseHold')->with($bad->external_id, 'hold_expired', \Mockery::any())->andThrow(new RuntimeException('db gone'));
            $mock->shouldReceive('releaseHold')->passthru();
        });

        $this->artisan('statamic:booking:release-holds')
            ->expectsOutputToContain('1 released, 1 failed')
            ->assertFailed();

        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame(Booking::STATUS_HELD, $bad->fresh()->status);
        $this->assertSame(Booking::STATUS_EXPIRED, $good->fresh()->status);
    }

    public function test_release_command_succeeds_and_counts(): void
    {
        $this->booking(['status' => Booking::STATUS_HELD, 'hold_expires_at' => '2026-12-07T07:00:00Z']);

        $this->artisan('statamic:booking:release-holds')->expectsOutputToContain('1 released, 0 failed')->assertSuccessful();
    }

    // 3. Payments without a trace

    public function test_payment_for_an_unknown_booking_is_logged(): void
    {
        Log::spy();

        app(BookingService::class)->paymentPaid('missing-id', 77);
        app(BookingService::class)->paymentRefunded('missing-id', 77);

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === [
            'booking_external_id' => 'missing-id', 'payment_id' => 77, 'reason' => 'not_found',
        ])->twice();
    }

    public function test_payment_for_a_booking_without_event_type_is_recorded_on_the_booking(): void
    {
        Log::spy();
        $booking = $this->booking(['event_type_id' => 99999]);

        app(BookingService::class)->paymentPaid($booking->external_id, 5);

        $this->assertSame('no_type', $booking->fresh()->meta['payment_problem']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['reason'] === 'no_type'
            && $context['booking_external_id'] === $booking->external_id && $context['payment_id'] === 5)->once();
    }

    public function test_payment_for_a_cancelled_booking_is_recorded_with_the_status(): void
    {
        Log::spy();
        $booking = $this->booking(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => '2026-12-07T07:00:00Z']);

        app(BookingService::class)->paymentPaid($booking->external_id, 5);

        $this->assertSame('status=cancelled', $booking->fresh()->meta['payment_problem']);
        $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['reason'] === 'status=cancelled')->once();
    }

    public function test_refund_for_another_payment_is_recorded_as_mismatch(): void
    {
        Log::spy();
        $booking = $this->booking(['meta' => ['payment_id' => 5]]);

        app(BookingService::class)->paymentRefunded($booking->external_id, 6);

        $this->assertSame('payment_mismatch', $booking->fresh()->meta['payment_problem']);
        $this->assertArrayNotHasKey('refunded', $booking->fresh()->meta);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['reason'] === 'payment_mismatch')->once();
    }

    // 4. Double booked

    public function test_host_mail_warns_loudly_about_a_double_booking(): void
    {
        $double = $this->booking(['meta' => ['conflict' => true]]);
        $plain = $this->booking(['meta' => []]);

        $this->assertStringContainsString('Double booked, please move one of the appointments', (new HostNotificationMail($double, $this->type))->render());
        $this->assertStringNotContainsString('Double booked', (new HostNotificationMail($plain, $this->type))->render());
    }

    public function test_cp_listing_row_flags_a_conflict(): void
    {
        $this->signIn('manage bookings');
        $double = (new ListedBooking($this->booking(['meta' => ['conflict' => true]])))->toArray(request());
        $past = (new ListedBooking($this->booking(['meta' => ['conflict' => 'past']])))->toArray(request());
        $plain = (new ListedBooking($this->booking()))->toArray(request());

        $this->assertSame('Double booked', $double['conflict_label']);
        $this->assertSame('Paid after the appointment', $past['conflict_label']);
        $this->assertNull($plain['conflict_label']);
    }

    // 5. Mail failures after commit

    public function test_mail_failure_after_commit_does_not_break_the_booking(): void
    {
        Exceptions::fake();
        $this->throwingMailer();

        $result = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), self::GUEST);

        $this->assertSame(Booking::STATUS_BOOKED, $result['booking']->status);
        $this->assertSame(1, Booking::count());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_failing_guest_mail_does_not_hold_back_the_host_mail(): void
    {
        Exceptions::fake();
        $queued = [];
        $this->mock(BookingMailer::class, function ($mock) use (&$queued): void {
            $mock->shouldReceive('queue')->andReturnUsing(function ($booking, $recipient, $mail) use (&$queued): bool {
                if ($mail instanceof BookingConfirmationMail) {
                    throw new RuntimeException('smtp down');
                }
                $queued[] = $mail::class;

                return true;
            });
        });

        app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), self::GUEST);

        $this->assertSame([HostNotificationMail::class], $queued);
    }

    public function test_missing_host_email_is_an_error_every_time_for_a_request(): void
    {
        Mail::fake();
        config(['statamic-booking.native.host_email' => '']);
        $this->type->update(['requires_confirmation' => true]);
        Log::spy();

        $first = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), self::GUEST)['booking'];
        $second = app(BookingService::class)->book($this->type, CarbonImmutable::parse('2026-12-08T11:00:00Z'), self::GUEST)['booking'];

        foreach ([$first, $second] as $booking) {
            Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['booking_external_id'] === $booking->external_id)->once();
        }
    }

    // 6. Abuse limits

    public function test_book_and_reschedule_have_their_own_throttle(): void
    {
        config(['statamic-booking.native.throttle.book_per_minute' => 2]);
        $url = self::PREFIX.'beratung/book';

        $this->postJson($url, ['website' => 'bot'])->assertOk();
        $this->postJson($url, ['website' => 'bot'])->assertOk();
        $this->postJson($url, ['website' => 'bot'])->assertStatus(429);
        // Browsing slots stays on the general bucket.
        $this->getJson(self::PREFIX.'beratung/slots?from=2026-12-08&to=2026-12-09')->assertOk();
        // Reschedule shares the bucket.
        $this->postJson(self::PREFIX.'manage/'.str_repeat('a', 40).'/reschedule', ['start' => '2026-12-08T10:00:00Z'])->assertStatus(429);
    }

    public function test_open_bookings_per_email_are_capped(): void
    {
        Mail::fake();
        $service = app(BookingService::class);
        $service->book($this->type, CarbonImmutable::parse('2026-12-08T09:00:00Z'), self::GUEST);
        $service->book($this->type, CarbonImmutable::parse('2026-12-08T10:00:00Z'), ['email' => 'MARIA@example.com'] + self::GUEST);
        $service->book($this->type, CarbonImmutable::parse('2026-12-08T11:00:00Z'), self::GUEST);

        try {
            $service->book($this->type, CarbonImmutable::parse('2026-12-08T12:00:00Z'), self::GUEST);
            $this->fail('The fourth open booking was accepted.');
        } catch (TooManyOpenBookingsException) {
            $this->assertSame(3, Booking::count());
        }

        // Another address, a past appointment and a cancelled one do not count.
        $service->book($this->type, CarbonImmutable::parse('2026-12-08T12:00:00Z'), ['email' => 'other@example.com'] + self::GUEST);
        Booking::query()->where('email', 'maria@example.com')->first()->update(['status' => Booking::STATUS_CANCELLED]);
        $service->book($this->type, CarbonImmutable::parse('2026-12-08T13:00:00Z'), self::GUEST);
        $this->assertSame(5, Booking::count());
    }

    public function test_cap_answers_422_with_a_neutral_message_and_can_be_switched_off(): void
    {
        Mail::fake();
        config(['statamic-booking.native.max_open_per_email' => 1]);
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => '2026-12-08T09:00:00Z'])->assertOk();

        $response = $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => '2026-12-08T10:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertStringNotContainsString('maria', strtolower($response->json('errors.email.0')));
        $this->assertSame(1, Booking::count());

        config(['statamic-booking.native.max_open_per_email' => 0]);
        $this->postJson(self::PREFIX.'beratung/book', self::GUEST + ['start' => '2026-12-08T10:00:00Z'])->assertOk();
        $this->assertSame(2, Booking::count());
    }

    // 7. Lengths

    public function test_guest_fields_have_length_limits_and_unknown_answers_are_dropped(): void
    {
        $this->type->update(['questions' => [
            ['handle' => 'topic', 'label' => 'Topic', 'type' => 'text', 'required' => false],
            ['handle' => 'story', 'label' => 'Story', 'type' => 'textarea', 'required' => false],
        ]]);
        $valid = ['name' => str_repeat('n', 200), 'email' => str_repeat('a', 242).'@example.com'];

        $this->assertSame(254, strlen($valid['email']));
        $this->assertSame($valid['name'], GuestValidation::validate($this->type, $valid + ['answers' => [
            'topic' => str_repeat('t', 2000), 'story' => str_repeat('s', 5000), 'ghost' => 'x',
        ]])['name']);
        $this->assertSame(['topic' => str_repeat('t', 2000), 'story' => str_repeat('s', 5000)], GuestValidation::validate($this->type, $valid + ['answers' => [
            'topic' => str_repeat('t', 2000), 'story' => str_repeat('s', 5000), 'ghost' => 'x',
        ]])['answers']);

        foreach ([
            ['name' => str_repeat('n', 201)],
            ['email' => str_repeat('a', 243).'@example.com'],
            ['answers' => ['topic' => str_repeat('t', 2001)]],
            ['answers' => ['story' => str_repeat('s', 5001)]],
        ] as $override) {
            try {
                GuestValidation::validate($this->type, $override + $valid);
                $this->fail('Too long input was accepted: '.json_encode(array_keys($override)));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // 8. Markdown in mails

    public function test_a_markdown_link_in_the_guest_name_is_no_link_in_the_host_mail(): void
    {
        $booking = $this->booking(['name' => '[Hier klicken](https://evil.test)', 'email' => 'x@example.com']);

        $html = (new HostNotificationMail($booking, $this->type))->render();

        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertStringContainsString('Hier klicken', $html);
    }

    public function test_markdown_text_escapes_control_characters_and_line_starts(): void
    {
        $this->assertSame('', MailText::markdown(null));
        $this->assertSame('plain Name', MailText::markdown('plain Name'));
        $this->assertSame('\\*a\\* \\_b\\_ \\`c\\` \\\\ \\#d \\!e', MailText::markdown('*a* _b_ `c` \\ #d !e'));
        $this->assertSame('&#91;x&#93;\\(y\\) &lt;b&gt; &amp;', MailText::markdown('[x](y) <b> &'));
        $this->assertSame("\\- item\n\\+ item\n1\\. item\n2\\) item", MailText::markdown("- item\n+ item\n1. item\n2) item"));
    }

    public function test_markdown_text_breaks_bare_urls_so_the_autolinker_leaves_them_alone(): void
    {
        foreach (['http://evil.test/x', 'see https://evil.test', 'www.evil.test', 'WWW.evil.test'] as $name) {
            $out = MailText::markdown($name);
            $this->assertStringNotContainsString('://', $out);
            $this->assertStringNotContainsStringIgnoringCase('www.', $out);
        }

        $html = (new HostNotificationMail($this->booking(['name' => 'Visit https://evil.test or www.evil.test', 'email' => 'x@example.com']), $this->type))->render();
        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertStringNotContainsString('href="http://www.evil.test', $html);
        $this->assertStringContainsString('evil.test', $html);
    }

    public function test_guest_name_with_markup_and_html_renders_as_text_in_the_host_mail(): void
    {
        $booking = $this->booking(['name' => '<script>alert(1)</script> *fett* # Titel', 'email' => 'x@example.com']);

        $html = (new HostNotificationMail($booking, $this->type))->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<strong>', $html);
        $this->assertStringContainsString('*fett*', $html);
    }

    // 9. CP blocks

    public function test_cp_blocks_with_unparseable_dates_answer_422_not_500(): void
    {
        $this->signIn('manage booking setup');

        $base = ['timezone' => 'Europe/Berlin', 'weekly' => [], 'overrides' => []];
        $this->patchJson('/cp/booking/availability', $base + ['blocks' => [['from' => 'not a date', 'to' => '2026-12-11T14:00:00.000Z']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.from');
        $this->patchJson('/cp/booking/availability', $base + ['blocks' => [['from' => ['2026-12-11'], 'to' => '2026-12-11T14:00:00.000Z']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.from');
        $this->patchJson('/cp/booking/availability', $base + ['blocks' => [['from' => '2026-12-11T13:00:00.000Z', 'to' => 'tomorrow-ish']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.to');
        $this->patchJson('/cp/booking/availability', $base + ['blocks' => [['from' => '2026-12-11T14:00:00.000Z', 'to' => '2026-12-11T13:00:00.000Z']]])
            ->assertUnprocessable()->assertJsonValidationErrors('blocks.0.to');
        $this->patchJson('/cp/booking/availability', $base + ['blocks' => [['from' => '2026-12-11T13:00:00.000Z', 'to' => '2026-12-11T14:00:00.000Z']]])
            ->assertOk();
    }
}

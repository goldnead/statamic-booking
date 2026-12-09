<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\Coaching\Contracts\Actor;
use Goldnead\Coaching\Contracts\Commands\CancelSession;
use Goldnead\Coaching\Contracts\Commands\CompleteSession;
use Goldnead\Coaching\Contracts\Commands\MarkNoShow;
use Goldnead\Coaching\Contracts\Commands\RescheduleSession;
use Goldnead\Coaching\Contracts\Commands\ScheduleSession;
use Goldnead\Coaching\Contracts\Commands\SessionCommand;
use Goldnead\Coaching\Contracts\SessionCommands;
use Goldnead\Coaching\Contracts\SessionResult;
use Goldnead\Coaching\Models\CoachingSession;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Tests\Fakes\BookingCheckout;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Statamic\Facades\User;

#[PreserveGlobalState(false)]
class CoachingBookingTest extends TestCase
{
    // Legt die Coaching-Tabellen von Hand an und wirft eine wieder weg.
    protected bool $changesSchema = true;

    private const START = '2026-12-08T10:00:00Z';

    private EventType $type;

    private BookingService $bookings;

    private ?SessionCommands $coaching = null;

    protected function setUp(): void
    {
        if (! class_exists(CoachingSession::class)) {
            require_once __DIR__.'/../Fakes/coaching.php';
        }

        parent::setUp();

        if (interface_exists(SessionCommands::class)) {
            $this->createCoachingTables();
            $this->restartTransaction();
        }

        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));
        config(['statamic-booking.native.host_email' => 'host@example.com', 'coaching.min_cancellation_notice_hours' => 24]);
        Schedule::current()->update(['weekly' => [
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        Mail::fake();
        $this->bookings = app(BookingService::class);
        $this->type = EventType::create([
            'handle' => 'coaching',
            'title' => 'Coaching',
            'duration_minutes' => 30,
            'coaching_mode' => 'credit',
            'location_value' => 'https://meeting.example.com',
        ]);

        if (interface_exists(SessionCommands::class)) {
            $this->setUpCoaching();
        }
    }

    /**
     * DDL committet unter MySQL die Test-Transaktion; deshalb ganz am Anfang,
     * vor allem, was der Test schreibt.
     */
    private function createCoachingTables(): void
    {
        Schema::create('coaching_students', function (Blueprint $table): void {
            $table->id();
            $table->integer('brand_id');
            $table->string('email');
            $table->string('user_id')->nullable();
        });
        Schema::create('coaching_session_types', function (Blueprint $table): void {
            $table->id();
            $table->integer('brand_id');
        });
        Schema::create('coaching_package_templates', function (Blueprint $table): void {
            $table->id();
            $table->integer('brand_id')->default(1);
            $table->integer('session_type_id')->nullable();
            $table->string('package_type')->default('single');
        });
        Schema::create('coaching_package_purchases', function (Blueprint $table): void {
            $table->id();
            $table->integer('brand_id');
            $table->integer('student_id');
            $table->integer('package_template_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_unlimited')->default(false);
            $table->integer('total_sessions')->default(1);
            $table->integer('used_sessions')->default(0);
            $table->integer('reserved_sessions')->default(0);
            $table->string('subscription_status')->nullable();
            $table->integer('credits_balance')->default(0);
            $table->integer('rollover_balance')->default(0);
            $table->timestamp('purchased_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
        });
    }

    private function setUpCoaching(): void
    {
        $this->coaching = new class implements SessionCommands
        {
            /** @var array<string, ScheduleSession> */
            public array $sessions = [];

            /** @var list<CancelSession> */
            public array $cancellations = [];

            /** @var list<RescheduleSession> */
            public array $moves = [];

            public bool $fail = false;

            public bool $reject = false;

            /** @var array<string, CoachingSession> */
            private array $states = [];

            /** @var array<int, array<string, true>> */
            private array $events = [];

            public function schedule(ScheduleSession $command): SessionResult
            {
                if ($this->fail) {
                    throw new RuntimeException('Coaching unavailable.');
                }

                if ($this->reject) {
                    return SessionResult::rejected('no_credit');
                }

                $session = $this->states[$command->externalId] ?? null;
                if ($session !== null) {
                    if ($this->seen($session, $command) || ($command->eventId === null && $session->scheduled_at->equalTo($command->scheduledAt))) {
                        return SessionResult::replayed($session);
                    }
                    if ($session->status !== CoachingSession::STATUS_SCHEDULED) {
                        return SessionResult::rejected('invalid_transition', $session);
                    }
                    if ($session->student_id !== $command->studentId || $session->package_purchase_id !== $command->packagePurchaseId) {
                        return SessionResult::rejected('ownership_mismatch', $session);
                    }

                    $session->scheduled_at = $command->scheduledAt;
                    $this->remember($session, $command);

                    return SessionResult::applied($session);
                }

                $session = new CoachingSession;
                $session->forceFill([
                    'external_id' => $command->externalId,
                    'student_id' => $command->studentId,
                    'package_purchase_id' => $command->packagePurchaseId,
                    'scheduled_at' => $command->scheduledAt,
                    'status' => CoachingSession::STATUS_SCHEDULED,
                    'credit_state' => $command->packagePurchaseId === null ? CoachingSession::CREDIT_NONE : CoachingSession::CREDIT_RESERVED,
                ]);

                if ($command->packagePurchaseId !== null) {
                    DB::table('coaching_package_purchases')->where('id', $command->packagePurchaseId)->increment('reserved_sessions');
                }
                $this->sessions[$command->externalId] = $command;
                $this->states[$command->externalId] = $session;
                $this->remember($session, $command);

                return SessionResult::applied($session, $session->credit_state);
            }

            public function reschedule(RescheduleSession $command): SessionResult
            {
                $this->moves[] = $command;
                $session = $this->states[$command->externalId] ?? null;
                if ($session === null) {
                    return SessionResult::rejected('session_not_found');
                }
                if ($this->seen($session, $command)) {
                    return SessionResult::replayed($session);
                }
                if ($session->status !== CoachingSession::STATUS_SCHEDULED) {
                    return SessionResult::rejected('invalid_transition', $session);
                }

                $newId = $command->newExternalId ?: $command->externalId;
                if ($newId !== $command->externalId) {
                    if (isset($this->states[$newId])) {
                        return SessionResult::rejected('identity_conflict');
                    }
                    $this->states[$newId] = $session;
                    $this->sessions[$newId] = $this->sessions[$command->externalId];
                    unset($this->states[$command->externalId], $this->sessions[$command->externalId]);
                    $session->external_id = $newId;
                } elseif ($command->eventId === null && $session->scheduled_at->equalTo($command->scheduledAt)) {
                    return SessionResult::replayed($session);
                }

                $session->scheduled_at = $command->scheduledAt;
                $this->remember($session, $command);

                return SessionResult::applied($session);
            }

            public function cancel(CancelSession $command): SessionResult
            {
                $this->cancellations[] = $command;
                $session = $this->states[$command->externalId] ?? null;
                $consume = $session !== null && $command->actor === Actor::Student
                    && ($command->occurredAt ?? now()) > $session->scheduled_at->copy()->subHours((int) config('coaching.min_cancellation_notice_hours', 24));

                return $this->settle($command, CoachingSession::STATUS_CANCELLED, $consume);
            }

            public function markNoShow(MarkNoShow $command): SessionResult
            {
                return $this->settle($command, CoachingSession::STATUS_NO_SHOW, true);
            }

            public function complete(CompleteSession $command): SessionResult
            {
                return $this->settle($command, CoachingSession::STATUS_COMPLETED, true);
            }

            private function settle(SessionCommand $command, string $status, bool $consume): SessionResult
            {
                $session = $this->states[$command->externalId] ?? null;
                if ($session === null) {
                    return SessionResult::rejected('session_not_found');
                }
                if ($this->seen($session, $command) || $session->status === $status) {
                    return SessionResult::replayed($session);
                }
                if ($session->status !== CoachingSession::STATUS_SCHEDULED) {
                    return SessionResult::rejected('invalid_transition', $session);
                }

                $effect = CoachingSession::CREDIT_NONE;
                if ($session->credit_state === CoachingSession::CREDIT_RESERVED) {
                    $purchase = DB::table('coaching_package_purchases')->where('id', $session->package_purchase_id);
                    $purchase->decrement('reserved_sessions');
                    if ($consume) {
                        $purchase->increment('used_sessions');
                    }
                    $effect = $consume ? CoachingSession::CREDIT_CONSUMED : CoachingSession::CREDIT_RELEASED;
                    $session->credit_state = $effect;
                }

                $session->status = $status;
                $this->remember($session, $command);

                return SessionResult::applied($session, $effect);
            }

            private function seen(CoachingSession $session, SessionCommand $command): bool
            {
                return isset($this->events[spl_object_id($session)][$command->eventId]);
            }

            private function remember(CoachingSession $session, SessionCommand $command): void
            {
                if ($command->eventId !== null && $command->eventId !== '') {
                    $this->events[spl_object_id($session)][$command->eventId] = true;
                }
            }
        };
        $this->app->instance(SessionCommands::class, $this->coaching);
    }

    private function student(?int $brandId = null): int
    {
        return DB::table('coaching_students')->insertGetId([
            'brand_id' => $brandId ?? BrandContext::currentId(),
            'email' => '  STUDENT@example.com ',
        ]);
    }

    private function purchase(int $student, ?string $expires = null, array $attributes = []): int
    {
        return DB::table('coaching_package_purchases')->insertGetId($attributes + [
            'brand_id' => BrandContext::currentId(),
            'student_id' => $student,
            'purchased_at' => '2026-12-01 08:00:00',
            'expires_at' => $expires,
        ]);
    }

    /** The guest only gets the manage link by mail, so tests read it from the confirmation. */
    private function bookedUrl(): string
    {
        $this->book()->assertOk();

        return $this->confirmedUrl();
    }

    private function fakeCheckout(): BookingCheckout
    {
        $checkout = new BookingCheckout;
        $this->app->instance('Goldnead\StatamicPayments\Support\Checkout', $checkout);

        return $checkout;
    }

    private function confirmedUrl(): string
    {
        $mail = Mail::queued(BookingConfirmationMail::class)->sole();
        $this->assertTrue($mail->hasTo('student@example.com'));
        $this->assertNotNull($mail->manageUrl);

        return $mail->manageUrl;
    }

    #[RunInSeparateProcess]
    public function test_coaching_booking_response_does_not_hand_out_the_manage_link(): void
    {
        $this->purchase($this->student());
        $response = $this->book()->assertOk();

        $response->assertExactJson(['status' => 'booked', 'manage_url' => null, 'check_email' => true]);
        $token = substr($this->confirmedUrl(), -40);
        $this->assertDoesNotMatchRegularExpression('/'.$token.'|\/manage\//', $response->getContent());
        $this->assertStringNotContainsString($token, json_encode($response->headers->all()));
        $this->assertStringContainsString('/manage/', $this->confirmedUrl());
        $this->get($this->confirmedUrl())->assertOk();
    }

    #[RunInSeparateProcess]
    public function test_coaching_booking_without_javascript_stays_on_the_page_with_a_notice(): void
    {
        $this->purchase($this->student());
        $response = $this->from('/book')->post('/!/statamic-booking/native/coaching/book', [
            'start' => self::START,
            'email' => 'student@example.com',
            'name' => 'Student',
        ]);

        $response->assertRedirect('/book')->assertSessionHas('statamic-booking.check_email', 'coaching');
        $this->assertStringNotContainsString('/manage/', (string) $response->headers->get('Location'));
        $this->assertSame(1, Booking::count());
    }

    #[RunInSeparateProcess]
    public function test_requested_coaching_booking_does_not_hand_out_the_manage_link_either(): void
    {
        $this->purchase($this->student());
        $this->type->update(['requires_confirmation' => true]);

        $this->book()->assertOk()->assertExactJson(['status' => 'requested', 'manage_url' => null, 'check_email' => true]);
    }

    #[RunInSeparateProcess]
    public function test_non_coaching_booking_still_returns_the_manage_link(): void
    {
        $this->type->update(['coaching_mode' => null]);
        $response = $this->book()->assertOk()->assertJsonPath('status', 'booked')->assertJsonMissing(['check_email' => true]);

        $this->assertSame($this->confirmedUrl(), $response->json('manage_url'));
        $this->post('/!/statamic-booking/native/coaching/book', [
            'start' => '2026-12-09T10:00:00Z',
            'email' => 'other@example.com',
            'name' => 'Other',
        ])->assertRedirect()->assertSessionMissing('statamic-booking.check_email');
    }

    #[RunInSeparateProcess]
    public function test_paid_coaching_checkout_returns_to_a_page_without_the_token(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        $checkout = $this->fakeCheckout();
        $this->purchase($this->student());
        $this->type->update(['price_cents' => 2500]);
        $this->book()->assertOk()->assertJsonPath('status', 'held');
        $booking = Booking::firstOrFail();

        $returnUrl = $checkout->arguments[2];
        $this->assertSame(route('statamic-booking.native.booked'), $returnUrl);
        $this->assertStringNotContainsString('/manage/', $returnUrl);
        $this->get($returnUrl)->assertOk()->assertSee('emailed you the link')->assertDontSee('/manage/');

        $this->bookings->paymentPaid($booking->external_id, 123);
        $this->assertStringContainsString('/manage/', $this->confirmedUrl());
    }

    #[RunInSeparateProcess]
    public function test_paid_non_coaching_checkout_still_returns_to_the_manage_link(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        $checkout = $this->fakeCheckout();
        $this->type->update(['coaching_mode' => null, 'price_cents' => 2500]);
        $this->book()->assertOk()->assertJsonPath('status', 'held');

        $this->assertStringContainsString('/manage/', $checkout->arguments[2]);
    }

    private function book(): TestResponse
    {
        return $this->postJson('/!/statamic-booking/native/coaching/book', [
            'start' => self::START,
            'email' => 'student@example.com',
            'name' => 'Student',
        ]);
    }

    #[RunInSeparateProcess]
    public function test_credit_requires_a_student_in_the_current_brand(): void
    {
        $otherStudent = $this->student(BrandContext::currentId() + 1);
        $this->purchase($otherStudent);

        $this->book()->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, Booking::count());
    }

    #[RunInSeparateProcess]
    public function test_credit_requires_available_units(): void
    {
        $unknown = $this->book()->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->purchase($this->student(), attributes: ['reserved_sessions' => 1]);

        $empty = $this->book()->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame($unknown->json('errors.email'), $empty->json('errors.email'));
        $this->assertSame(0, Booking::count());
    }

    #[RunInSeparateProcess]
    public function test_credit_selects_the_first_compatible_purchase_by_expiry_then_age(): void
    {
        $brand = BrandContext::currentId();
        $type = DB::table('coaching_session_types')->insertGetId(['brand_id' => $brand]);
        $wrongType = DB::table('coaching_session_types')->insertGetId(['brand_id' => $brand]);
        $template = DB::table('coaching_package_templates')->insertGetId(['session_type_id' => $wrongType]);
        $this->type->update(['coaching_session_type_id' => $type]);
        $student = $this->student();
        DB::table('coaching_students')->where('id', $student)->update(['email' => ' Student@Example.com ']);
        $this->purchase($student);
        $this->purchase($student, '2027-03-01 00:00:00');
        $this->purchase($student, '2026-12-10 00:00:00', ['package_template_id' => $template]);
        $this->purchase($student, '2027-02-01 00:00:00');
        $earliest = $this->purchase($student, '2027-02-01 00:00:00', ['purchased_at' => '2026-11-01 00:00:00']);

        $this->book()->assertOk();
        $booking = Booking::firstOrFail();
        $session = $this->coaching->sessions[$booking->external_id];
        $this->assertSame($earliest, $session->packagePurchaseId);
        $this->assertSame($type, $session->sessionTypeId);
        $this->assertSame('statamic-booking', $session->source);
        $this->assertSame('Coaching', $session->title);
        $this->assertSame(30, $session->durationMinutes);
        $this->assertSame('https://meeting.example.com', $session->meetingUrl);
        $this->assertSame('applied', $booking->meta['coaching']['outcome']);
    }

    #[RunInSeparateProcess]
    public function test_credit_matches_the_linked_statamic_user_email(): void
    {
        $student = $this->student();
        $user = User::make()->email('Student@Example.com');
        $user->save();
        DB::table('coaching_students')->where('id', $student)->update([
            'email' => 'different@example.com',
            'user_id' => $user->id(),
        ]);
        $this->purchase($student);

        $this->book()->assertOk();
        $booking = Booking::firstOrFail();
        $this->assertSame($student, $this->coaching->sessions[$booking->external_id]->studentId);
    }

    #[RunInSeparateProcess]
    public function test_paid_booking_reserves_credit_only_after_payment(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        $purchase = $this->purchase($this->student());
        $this->type->update(['price_cents' => 2500]);
        $this->book()->assertOk()->assertJsonPath('status', 'held');
        $booking = Booking::firstOrFail();
        $this->assertSame([], $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0]);

        $this->bookings->paymentPaid($booking->external_id, 123);
        $this->bookings->paymentPaid($booking->external_id, 123);

        $this->assertSame(Booking::STATUS_BOOKED, $booking->refresh()->status);
        $this->assertArrayHasKey($booking->external_id, $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1]);

        $this->bookings->cancelByHost($booking);
        $this->assertTrue($booking->refresh()->meta['refund_due']);
        $this->assertSame('released', $booking->meta['coaching']['credit_effect']);
        $this->assertSame('replayed', $this->coaching->cancel(new CancelSession(
            source: 'statamic-booking',
            externalId: $booking->external_id,
            actor: Actor::Student,
        ))->outcome->value);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_paid_booking_cancelled_by_guest_inside_notice_consumes_credit(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        $purchase = $this->purchase($this->student());
        $this->type->update(['price_cents' => 2500]);
        $this->book()->assertOk()->assertJsonPath('status', 'held');
        $booking = Booking::firstOrFail();
        $this->bookings->paymentPaid($booking->external_id, 123);
        $this->assertArrayHasKey($booking->external_id, $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1]);

        $this->travelTo(CarbonImmutable::parse('2026-12-08T08:00:00Z'));
        $this->bookings->cancel($booking->refresh(), CarbonImmutable::parse('2026-12-08T08:00:00Z'));

        $booking->refresh();
        $this->assertSame(Booking::STATUS_CANCELLED, $booking->status);
        $this->assertSame('consumed', $booking->meta['coaching']['credit_effect']);
        $this->assertTrue($booking->meta['refund_due']);
        $command = $this->coaching->cancellations[0];
        $this->assertSame(Actor::Student, $command->actor);
        $this->assertTrue($command->occurredAt->equalTo('2026-12-08T08:00:00Z'));
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => 1]);
    }

    public static function cancellationTimes(): array
    {
        return [
            'exactly on time' => ['2026-12-07T10:00:00Z', 0],
            'late' => ['2026-12-08T08:00:00Z', 1],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('cancellationTimes')]
    public function test_guest_cancellation_passes_the_actual_time_to_coaching(string $cancelAt, int $used): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->bookedUrl();
        $this->travelTo(CarbonImmutable::parse($cancelAt));

        $this->get($url)->assertOk()->assertSee($used ? 'will be used if you cancel' : 'less than 24 hours');
        $this->postJson($url.'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => $used]);
        $command = $this->coaching->cancellations[0];
        $this->assertSame(Actor::Student, $command->actor);
        $this->assertTrue($command->occurredAt->equalTo($cancelAt));
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('student@example.com') && str_contains($mail->render(), $used ? 'was used' : 'was returned'));
    }

    #[RunInSeparateProcess]
    public function test_rescheduling_and_replay_keep_one_reservation_and_the_new_identity(): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->bookedUrl();
        $old = Booking::firstOrFail();

        $newUrl = $this->postJson($url.'/reschedule', ['start' => '2026-12-09T10:00:00Z'])->assertOk()->json('manage_url');
        $new = Booking::where('external_id', '!=', $old->external_id)->firstOrFail();
        BookingRescheduled::dispatch($new, [], $old->external_id);
        $move = $this->coaching->moves[0];
        $this->assertSame($old->external_id, $move->externalId);
        $this->assertSame($new->external_id, $move->newExternalId);
        $this->assertTrue($move->scheduledAt->equalTo('2026-12-09T10:00:00Z'));
        $this->assertSame('replayed', $new->refresh()->meta['coaching']['outcome']);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1, 'used_sessions' => 0]);

        $this->postJson($newUrl.'/cancel')->assertOk();
        $this->assertSame($new->external_id, $this->coaching->cancellations[0]->externalId);
    }

    #[RunInSeparateProcess]
    public function test_tracking_an_unknown_guest_leaves_a_booking_without_a_session(): void
    {
        $this->type->update(['coaching_mode' => 'track']);

        $this->book()->assertOk();
        $this->assertSame(['outcome' => 'no_student'], Booking::firstOrFail()->meta['coaching']);
        $this->assertSame([], $this->coaching->sessions);
    }

    #[RunInSeparateProcess]
    public function test_confirming_a_request_creates_the_session_and_host_cancellation_releases_credit(): void
    {
        $purchase = $this->purchase($this->student());
        $this->type->update(['requires_confirmation' => true]);

        $this->book()->assertOk()->assertJsonPath('status', 'requested');
        $this->assertSame([], $this->coaching->sessions);
        $booking = Booking::firstOrFail();
        $this->bookings->confirm($booking);
        $this->assertArrayHasKey($booking->external_id, $this->coaching->sessions);

        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:00:00Z'));
        $this->bookings->cancelByHost($booking);
        $this->assertSame(Actor::Coach, $this->coaching->cancellations[0]->actor);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_coaching_rejection_keeps_the_booking_and_warns_the_host(): void
    {
        $this->purchase($this->student());
        $this->coaching->reject = true;

        $this->book()->assertOk();
        // assertEquals: MySQL ordnet die Schluessel einer JSON-Spalte neu.
        $this->assertEquals(['outcome' => 'rejected', 'reason' => 'no_credit'], Booking::firstOrFail()->meta['coaching']);
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => str_contains($mail->render(), 'could not be synchronized'));
    }

    #[RunInSeparateProcess]
    public function test_coaching_exception_keeps_the_booking(): void
    {
        $this->purchase($this->student());
        $this->coaching->fail = true;

        $this->book()->assertOk();
        $this->assertEquals(['outcome' => 'error', 'reason' => 'exception'], Booking::firstOrFail()->meta['coaching']);
    }

    #[RunInSeparateProcess]
    public function test_disabling_coaching_does_not_discard_the_session_on_move_or_cancel(): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->bookedUrl();
        $this->type->update(['coaching_mode' => null]);

        $newUrl = $this->postJson($url.'/reschedule', ['start' => '2026-12-09T10:00:00Z'])->assertOk()->json('manage_url');
        $this->assertCount(1, $this->coaching->moves);
        $this->postJson($newUrl.'/cancel')->assertOk();
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_cancellation_event_reaches_coaching_after_type_is_deleted(): void
    {
        $purchase = $this->purchase($this->student());
        $this->book()->assertOk();
        $booking = Booking::firstOrFail();
        $this->type->delete();
        $booking->refresh()->update(['status' => Booking::STATUS_CANCELLED, 'cancelled_at' => now()]);
        BookingCancelled::dispatch($booking, byGuest: true);

        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_student_queries_run_outside_the_schedule_lock(): void
    {
        $this->purchase($this->student());
        // RefreshDatabase haelt eine aeussere Transaktion offen; gezaehlt wird
        // ab dort.
        $base = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'select') && str_contains($query->sql, 'coaching_students')) {
                $queries[] = [$query->sql, $query->connection->transactionLevel()];
            }
        });

        $this->book()->assertOk();
        $this->assertStringContainsString('lower(trim(email))', $queries[0][0]);
        $this->assertSame($base, $queries[0][1]);
        $this->assertSame($base + 1, $queries[1][1]);
    }

    #[RunInSeparateProcess]
    public function test_late_coaching_appointment_can_only_be_cancelled(): void
    {
        $this->purchase($this->student());
        $this->type->update(['cancel_cutoff_hours' => 1]);
        $url = $this->bookedUrl();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T10:01:00Z'));

        $this->get($url.'?reschedule=1')->assertOk()->assertDontSee('Reschedule</a>', false)
            ->assertSee('The reserved coaching credit will be used if you cancel.');
        $this->postJson($url.'/reschedule', ['start' => '2026-12-09T10:00:00Z'])->assertConflict()
            ->assertJsonPath('message', 'This appointment can no longer be rescheduled. The reserved coaching credit will be used if you cancel.');
        $this->postJson($url.'/cancel')->assertOk();
    }

    #[RunInSeparateProcess]
    public function test_the_longer_event_cutoff_can_block_moves_while_credit_is_still_refundable(): void
    {
        $purchase = $this->purchase($this->student());
        $this->type->update(['cancel_cutoff_hours' => 25]);
        $url = $this->bookedUrl();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T09:30:00Z'));

        $this->postJson($url.'/reschedule', ['start' => '2026-12-09T10:00:00Z'])->assertConflict()
            ->assertJsonPath('message', 'This appointment can no longer be rescheduled.');
        $this->postJson($url.'/cancel')->assertOk();
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_booking_made_and_cancelled_replays_do_not_change_credit_twice(): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->bookedUrl();
        $booking = Booking::firstOrFail();

        BookingMade::dispatch($booking, []);
        $this->assertSame('replayed', $this->coaching->schedule($this->coaching->sessions[$booking->external_id])->outcome->value);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1]);
        $this->postJson($url.'/cancel')->assertOk();
        BookingCancelled::dispatch($booking->refresh(), byGuest: true);

        $this->assertSame('replayed', $booking->refresh()->meta['coaching']['outcome']);
        $this->assertSame('released', $booking->meta['coaching']['credit_effect']);
        $this->assertSame('replayed', $this->coaching->cancel(new CancelSession(
            source: 'statamic-booking',
            externalId: $booking->external_id,
            actor: Actor::Student,
        ))->outcome->value);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_booking_made_redelivered_through_the_event_keeps_one_session_and_one_credit(): void
    {
        $purchase = $this->purchase($this->student());
        $this->book()->assertOk();
        $booking = Booking::firstOrFail();
        $this->assertCount(1, $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1]);

        event(new BookingMade($booking, []));

        $this->assertCount(1, $this->coaching->sessions);
        $this->assertSame('applied', $booking->refresh()->meta['coaching']['outcome']);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1, 'used_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_host_rejects_a_request_without_reserving_credit(): void
    {
        $purchase = $this->purchase($this->student());
        $this->type->update(['requires_confirmation' => true]);
        $this->book()->assertOk()->assertJsonPath('status', 'requested');
        $booking = Booking::firstOrFail();
        $this->bookings->reject($booking);

        $this->assertSame(Booking::STATUS_REJECTED, $booking->refresh()->status);
        $this->assertArrayNotHasKey('coaching', $booking->meta);
        $this->assertSame([], $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0]);
    }

    #[RunInSeparateProcess]
    public function test_reschedule_retries_with_the_new_identity_if_the_old_session_is_missing(): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->bookedUrl();
        $old = Booking::firstOrFail();
        $this->postJson($url.'/reschedule', ['start' => '2026-12-09T10:00:00Z'])->assertOk();
        $new = Booking::where('external_id', '!=', $old->external_id)->firstOrFail();

        $new->update(['meta' => array_replace($new->meta, ['coaching' => ['session_external_id' => $old->external_id]])]);
        BookingRescheduled::dispatch($new, [], $old->external_id);

        $this->assertSame($old->external_id, $this->coaching->moves[1]->externalId);
        $this->assertSame($new->external_id, $this->coaching->moves[2]->externalId);
        $this->assertSame($new->external_id, $new->refresh()->meta['coaching']['session_external_id']);
        $this->assertSame('replayed', $new->meta['coaching']['outcome']);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 1]);
    }

    #[RunInSeparateProcess]
    public function test_failed_credit_check_reports_unavailability(): void
    {
        // DDL committet, was setUp() schon geschrieben hat; der Rest des Tests
        // laeuft wieder in einer Transaktion, und das Aufraeumen unten holt
        // das Committete zurueck, weil dieser Test in einem eigenen Prozess
        // laeuft und die Datenbank sonst den naechsten Tests im Hauptprozess
        // hinterlassen wuerde.
        Schema::drop('coaching_students');
        $this->restartTransaction();
        $this->beforeApplicationDestroyed(function (): void {
            DB::table((new EventType)->getTable())->delete();
            DB::table((new Schedule)->getTable())->delete();
        });
        Log::spy();

        $this->book()->assertStatus(503)->assertJsonPath('message', 'Booking is currently unavailable.');
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context) => $message === 'statamic-booking: could not check coaching credit.' && $context['exception'] instanceof \Throwable,
        )->once();
        $this->assertSame(0, Booking::count());
    }

    #[RunInSeparateProcess]
    public function test_payment_for_a_past_appointment_does_not_reserve_credit(): void
    {
        require_once __DIR__.'/../Fakes/payments.php';

        $purchase = $this->purchase($this->student());
        $this->type->update(['price_cents' => 2500]);
        $this->book()->assertOk()->assertJsonPath('status', 'held');
        $booking = Booking::firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-12-08T11:00:00Z'));
        $this->bookings->paymentPaid($booking->external_id, 123);

        $this->assertSame('past', $booking->refresh()->meta['conflict']);
        $this->assertSame('skipped_past', $booking->meta['coaching']['outcome']);
        $this->assertSame([], $this->coaching->sessions);
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0]);
    }
}

<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Facades\BrandContext;
use Goldnead\Coaching\Contracts\Actor;
use Goldnead\Coaching\Contracts\Commands\CancelSession;
use Goldnead\Coaching\Contracts\Commands\RescheduleSession;
use Goldnead\Coaching\Contracts\Commands\ScheduleSession;
use Goldnead\Coaching\Contracts\Outcome;
use Goldnead\Coaching\Contracts\SessionCommands;
use Goldnead\Coaching\Contracts\SessionResult;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
    private const START = '2026-12-08T10:00:00Z';

    private EventType $type;

    private BookingService $bookings;

    private ?SessionCommands $coaching = null;

    protected function setUp(): void
    {
        if ($this->name() !== 'test_booking_behaves_as_before_without_coaching') {
            require_once __DIR__.'/../Fakes/coaching.php';
        }

        parent::setUp();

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

    private function setUpCoaching(): void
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
            $table->timestamp('purchased_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
        });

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

            public function schedule(ScheduleSession $command): SessionResult
            {
                if ($this->fail) {
                    throw new RuntimeException('Coaching unavailable.');
                }

                if ($this->reject) {
                    return new SessionResult(Outcome::Rejected, 'no_credit');
                }

                if (isset($this->sessions[$command->externalId])) {
                    return new SessionResult(Outcome::Replayed);
                }

                if ($command->packagePurchaseId !== null) {
                    DB::table('coaching_package_purchases')->where('id', $command->packagePurchaseId)->increment('reserved_sessions');
                }
                $this->sessions[$command->externalId] = $command;

                return new SessionResult(Outcome::Applied);
            }

            public function reschedule(RescheduleSession $command): SessionResult
            {
                $this->moves[] = $command;
                $session = $this->sessions[$command->externalId] ?? null;
                if ($session === null) {
                    return new SessionResult(Outcome::Rejected, 'session_not_found');
                }

                if ($command->externalId === $command->newExternalId) {
                    return new SessionResult(Outcome::Replayed);
                }

                unset($this->sessions[$command->externalId]);
                $this->sessions[$command->newExternalId] = $session;

                return new SessionResult(Outcome::Applied);
            }

            public function cancel(CancelSession $command): SessionResult
            {
                $this->cancellations[] = $command;
                $session = $this->sessions[$command->externalId] ?? null;
                if ($session === null) {
                    return new SessionResult(Outcome::Rejected, 'session_not_found');
                }

                if ($session->packagePurchaseId !== null) {
                    $purchase = DB::table('coaching_package_purchases')->where('id', $session->packagePurchaseId);
                    $purchase->decrement('reserved_sessions');
                    if ($command->actor === Actor::Student && $command->occurredAt > $session->scheduledAt->subHours(24)) {
                        $purchase->increment('used_sessions');
                    }
                }
                unset($this->sessions[$command->externalId]);

                return new SessionResult(Outcome::Applied);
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
        $this->purchase($this->student(), attributes: ['reserved_sessions' => 1]);

        $this->book()->assertUnprocessable()->assertJsonValidationErrors('email');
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
        $url = $this->book()->assertOk()->json('manage_url');
        $this->travelTo(CarbonImmutable::parse($cancelAt));

        $this->get($url)->assertOk()->assertSee('less than 24 hours');
        $this->postJson($url.'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('coaching_package_purchases', ['id' => $purchase, 'reserved_sessions' => 0, 'used_sessions' => $used]);
        $command = $this->coaching->cancellations[0];
        $this->assertSame(Actor::Student, $command->actor);
        $this->assertTrue($command->occurredAt->equalTo($cancelAt));
        Mail::assertQueued(BookingCancelledMail::class, fn ($mail) => $mail->hasTo('student@example.com') && $mail->coachingNoticeHours === 24);
    }

    #[RunInSeparateProcess]
    public function test_rescheduling_and_replay_keep_one_reservation_and_the_new_identity(): void
    {
        $purchase = $this->purchase($this->student());
        $url = $this->book()->assertOk()->json('manage_url');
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
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'no_credit'], Booking::firstOrFail()->meta['coaching']);
        Mail::assertQueued(HostNotificationMail::class, fn ($mail) => str_contains($mail->render(), 'could not be synchronized'));
    }

    #[RunInSeparateProcess]
    public function test_coaching_exception_keeps_the_booking(): void
    {
        $this->purchase($this->student());
        $this->coaching->fail = true;

        $this->book()->assertOk();
        $this->assertSame(['outcome' => 'error', 'reason' => 'exception'], Booking::firstOrFail()->meta['coaching']);
    }

    #[RunInSeparateProcess]
    public function test_booking_behaves_as_before_without_coaching(): void
    {
        $this->assertFalse(interface_exists(SessionCommands::class));
        $url = $this->book()->assertOk()->json('manage_url');
        $this->assertArrayNotHasKey('coaching', Booking::firstOrFail()->meta);
        $this->travelTo(CarbonImmutable::parse('2026-12-08T09:00:00Z'));
        $this->postJson($url.'/cancel')->assertConflict();
    }
}

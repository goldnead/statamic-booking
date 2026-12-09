<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\BrandContext\Contracts\SenderIdentityResolver;
use Goldnead\BrandContext\Sending\SenderIdentity;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class OptionalBookingIntegrationsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/booking-integrations.php';

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->instance('leadhub', new class
        {
            public array $events = [];

            public array $contacts = [];

            public function findByEmail(string $email): ?array
            {
                if ($this->fail) {
                    throw new RuntimeException('CRM unavailable.');
                }

                return $this->contacts[$email] ?? null;
            }

            public function create(array $attributes): void
            {
                $this->contacts[$attributes['email']] = $attributes;
            }

            public bool $fail = false;

            public function ingest(array $event): void
            {
                if ($this->fail) {
                    throw new RuntimeException('CRM unavailable.');
                }

                $this->events[] = $event;
            }
        });
        $app->instance('webhook-manager', new class
        {
            public array $triggers = [];

            public function registerEventTrigger(string $event, array $config): void
            {
                $this->triggers[$event] = $config;
            }
        });
        $app->instance('email-templates.registry', new class
        {
            public array $definitions = [];

            public function register(array $definition): void
            {
                $this->definitions[$definition['slug']] = $definition;
            }
        });
        $app->instance('email-templates', new class
        {
            public array $overrides = [];

            public function resolve(string $slug): ?object
            {
                return $this->overrides[$slug] ?? null;
            }
        });
    }

    public function test_leadhub_creates_only_missing_native_contacts_after_commit(): void
    {
        $booking = $this->booking();
        $crm = app('leadhub');

        DB::transaction(function () use ($booking, $crm): void {
            BookingRequested::dispatch($booking);
            $this->assertSame([], $crm->contacts);
        });
        $this->assertSame([
            'email' => 'guest@example.com',
            'full_name' => '<Maria>',
            'source' => 'booking',
        ], $crm->contacts['guest@example.com'] ?? null);

        $crm->contacts['guest@example.com']['full_name'] = 'Existing Name';
        BookingMade::dispatch($booking);
        BookingMade::dispatch(new Booking(['email' => 'provider@example.com']));
        $this->assertSame('Existing Name', $crm->contacts['guest@example.com']['full_name']);
        $this->assertCount(1, $crm->contacts);
        $this->assertSame([], $crm->events);

        Log::spy();
        $crm->fail = true;
        BookingMade::dispatch($booking);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_webhook_manager_receives_labelled_answers_for_the_four_events(): void
    {
        $triggers = app('webhook-manager')->triggers;
        $this->assertSame([
            BookingMade::class, BookingRequested::class, BookingRescheduled::class, BookingCancelled::class,
        ], array_keys($triggers));
        $this->assertSame(['booking.made', 'booking.requested', 'booking.rescheduled', 'booking.cancelled'], array_column($triggers, 'handle'));

        $booking = $this->booking();
        $booking->eventType->update(['questions' => [['handle' => 'topic', 'label' => 'Your topic', 'type' => 'text']]]);
        $booking->update(['meta' => ['answers' => ['topic' => 'Test']]]);
        foreach ($triggers as $event => $trigger) {
            $this->assertSame([
                'reference' => 'abc',
                'external_id' => 'abc',
                'status' => 'booked',
                'event_type' => 'consultation',
                'scheduled_at' => '2026-12-10T13:30:00+00:00',
                'duration' => 30,
                'timezone' => 'Europe/Berlin',
                'name' => '<Maria>',
                'email' => 'guest@example.com',
                'meeting_url' => 'https://meeting.example.com',
                'endpoint' => 'native:consultation',
                'type_snapshot' => null,
                'answers' => [['handle' => 'topic', 'label' => 'Your topic', 'value' => 'Test']],
                // W2-7: appended keys, existing ones keep their order.
                'kind' => 'single',
                'session_id' => null,
                'seats_left' => null,
                'capacity' => null,
                'hosts' => [['id' => $booking->host_id, 'name' => $booking->host()->first()->name]],
            ], $trigger['payload'](new $event($booking)));
        }
    }

    public function test_webhook_payload_carries_no_internal_snapshot_settings(): void
    {
        $booking = $this->booking();
        $booking->update(['type_snapshot' => [
            'title' => 'Consultation', 'duration_minutes' => 30, 'price_cents' => null, 'currency' => null,
            'location_type' => 'link', 'location_value' => 'https://meeting.example.com', 'language' => 'en',
            'redirect_url' => 'https://secret.example.com/thanks', 'cancel_cutoff_hours' => 5,
            'questions' => [['handle' => 'topic', 'label' => 'Your topic', 'type' => 'text']],
        ]]);
        $booking->update(['meta' => ['answers' => ['topic' => 'Test']]]);

        $payload = array_values(app('webhook-manager')->triggers)[0]['payload'](new BookingMade($booking));
        $this->assertSame(['title', 'duration_minutes', 'price_cents', 'currency', 'location_type', 'location_value', 'language'], array_keys($payload['type_snapshot']));
        $this->assertSame([['handle' => 'topic', 'label' => 'Your topic', 'value' => 'Test']], $payload['answers']);
        $this->assertSame('single', $payload['kind']);
    }

    public function test_managed_mail_uses_brand_sender_and_keeps_calendar_and_host_refund_notice(): void
    {
        $definitions = app('email-templates.registry')->definitions;
        $this->assertSame(['booking-confirmed', 'booking-requested', 'booking-host', 'booking-cancelled'], array_keys($definitions));
        $this->assertSame(['name', 'event_type', 'start_local', 'timezone', 'location', 'manage_url'], array_keys($definitions['booking-confirmed']['placeholders']));
        $sender = new class implements SenderIdentityResolver
        {
            public array $brands = [];

            public function resolve(?int $brandId): SenderIdentity
            {
                $this->brands[] = $brandId;

                return SenderIdentity::of('array', 'bookings@example.com', 'Booking host', 'en');
            }
        };
        $this->app->instance(SenderIdentityResolver::class, $sender);
        config(['queue.default' => 'sync']);

        app('email-templates')->overrides = [
            'booking-confirmed' => (object) [
                'subject' => 'Your {{ event_type }}',
                'body' => '<p>{{ name }} · {{ start_local }} · {{ timezone }} · {{ location }} · {{ manage_url }}</p>',
            ],
            'booking-cancelled' => (object) ['subject' => 'Cancelled', 'body' => '<html><body>{{ event_type }}</body></html>'],
        ];
        $booking = $this->booking();
        $type = $booking->eventType;
        $type->update(['questions' => [['handle' => 'topic', 'label' => 'Your topic', 'type' => 'text']]]);
        $booking->update(['meta' => array_replace($booking->meta, ['answers' => ['topic' => '<guest answer>']])]);
        $mailer = app(BookingMailer::class);
        $mailer->queue($booking, 'guest@example.com', new BookingConfirmationMail($booking, $type, 'host@example.com', 'https://example.com/manage'));

        $booking->status = Booking::STATUS_CANCELLED;
        $mailer->queue($booking, 'host@example.com', new BookingCancelledMail($booking, $type, 'host@example.com', true));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $confirmation = $messages[0]->getOriginalMessage();
        $cancellation = $messages[1]->getOriginalMessage();
        $this->assertSame([12, 12], $sender->brands);
        $this->assertSame('bookings@example.com', $confirmation->getFrom()[0]->getAddress());
        $this->assertSame('Your Consultation', $confirmation->getSubject());
        $this->assertStringContainsString('&lt;Maria&gt; · 2026-12-10 14:30 CET · Europe/Berlin · https://meeting.example.com · https://example.com/manage', $confirmation->getHtmlBody());
        $this->assertStringContainsString('<dt>Your topic</dt><dd>&lt;guest answer&gt;</dd>', $confirmation->getHtmlBody());
        $this->assertStringContainsString('METHOD:REQUEST', $confirmation->getAttachments()[0]->getBody());
        $this->assertStringContainsString('Please refund the payment', $cancellation->getHtmlBody());
        $this->assertStringContainsString('METHOD:CANCEL', $cancellation->getAttachments()[0]->getBody());
    }

    private function booking(): Booking
    {
        $type = EventType::create(['handle' => 'consultation', 'title' => 'Consultation', 'duration_minutes' => 30]);

        return Booking::create([
            'external_id' => 'abc',
            'endpoint' => 'native:consultation',
            'status' => 'booked',
            'event_type_id' => $type->id,
            'name' => '<Maria>',
            'email' => 'guest@example.com',
            'scheduled_at' => '2026-12-10T13:30:00Z',
            'duration_minutes' => 30,
            'timezone' => 'Europe/Berlin',
            'meeting_url' => 'https://meeting.example.com',
            'meta' => ['brand_id' => 12],
        ]);
    }
}

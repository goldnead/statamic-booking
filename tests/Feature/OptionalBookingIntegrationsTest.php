<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Goldnead\BrandContext\Contracts\SenderIdentityResolver;
use Goldnead\BrandContext\Sending\SenderIdentity;
use Goldnead\StatamicBooking\Events\BookingCancelled;
use Goldnead\StatamicBooking\Events\BookingMade;
use Goldnead\StatamicBooking\Events\BookingRequested;
use Goldnead\StatamicBooking\Events\BookingRescheduled;
use Goldnead\StatamicBooking\Integrations\BrandContext\BookingMailer;
use Goldnead\StatamicBooking\Integrations\EmailTemplates\BookingTemplates;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\Mail\BookingCancelledMail;
use Goldnead\StatamicBooking\Native\Mail\BookingConfirmationMail;
use Goldnead\StatamicBooking\Native\Mail\BookingProposedMail;
use Goldnead\StatamicBooking\Native\Mail\BookingReminderMail;
use Goldnead\StatamicBooking\Native\Mail\HostNotificationMail;
use Goldnead\StatamicBooking\Native\Mail\MeetingLinkMail;
use Goldnead\StatamicBooking\Native\TypeSnapshot;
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
        $this->assertSame(['booking-confirmed', 'booking-requested', 'booking-host', 'booking-cancelled', 'booking-cancelled-host', 'booking-rejected', 'booking-proposed', 'booking-reminder', 'booking-meeting-link'], array_keys($definitions));
        $this->assertSame(['name', 'event_type', 'start_local', 'timezone', 'location', 'manage_url', 'first_name', 'email', 'start_text', 'status', 'meeting_url', 'timezone_note', 'reason_text', 'location_url', 'location_text', 'booking_url'], array_keys($definitions['booking-confirmed']['placeholders']));
        $proposedBody = $definitions['booking-proposed']['defaults']()['body'];
        $this->assertStringNotContainsString('{{ start_local }}', $proposedBody);
        $this->assertStringNotContainsString('{{ location }}', $proposedBody);
        foreach (['proposal_1_text', 'proposal_1_url', 'proposal_2_text', 'proposal_2_url', 'proposal_3_text', 'proposal_3_url', 'decline_url'] as $key) {
            $this->assertNotEmpty($definitions['booking-proposed']['placeholders'][$key]['example']);
            $this->assertStringContainsString('{{ '.$key.' }}', $proposedBody);
        }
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

    public function test_reminder_and_meeting_link_use_their_managed_template(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-reminder' => (object) ['subject' => 'Morgen: {{ event_type }}', 'body' => '<p>Hallo {{ first_name }}, {{ start_text }} · {{ meeting_url }}</p>'],
            'booking-meeting-link' => (object) ['subject' => 'Link: {{ event_type }}', 'body' => '<p>{{ meeting_url }}</p>'],
        ];
        $booking = $this->booking();
        $booking->update(['name' => 'Maria Beispiel']);
        $type = $booking->eventType;
        $mailer = app(BookingMailer::class);
        $mailer->queue($booking, 'guest@example.com', new BookingReminderMail($booking, $type));
        $mailer->queue($booking, 'guest@example.com', new MeetingLinkMail($booking, $type, 'host@example.com'));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $reminder = $messages[0]->getOriginalMessage();
        $link = $messages[1]->getOriginalMessage();
        $this->assertSame('Morgen: Consultation', $reminder->getSubject());
        $this->assertStringContainsString('Hallo Maria,', $reminder->getHtmlBody());
        $this->assertStringContainsString('https://meeting.example.com', $reminder->getHtmlBody());
        $this->assertSame('Link: Consultation', $link->getSubject());
        $this->assertStringNotContainsString('{{', $reminder->getHtmlBody().$link->getHtmlBody());
    }

    public function test_cancel_reason_shows_escaped_in_both_cancellation_mails_and_vanishes_without_reason(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-cancelled' => (object) ['subject' => 'Absage', 'body' => '<p>Hallo</p><p>Grund: {{ reason_text }}</p><p>Ende</p>'],
            'booking-cancelled-host' => (object) ['subject' => 'Absage Host', 'body' => '<p>Hallo</p><p>Grund: {{ reason_text }}</p><p>Ende</p>'],
        ];
        $booking = $this->booking();
        $type = $booking->eventType;
        $mailer = app(BookingMailer::class);

        $ohne = $booking->replicate();
        $mailer->queue($ohne, 'guest@example.com', new BookingCancelledMail($ohne, $type, 'host@example.com'));
        $mailer->queue($ohne, 'host@example.com', new BookingCancelledMail($ohne, $type, 'host@example.com', forHost: true));

        $mit = $booking->replicate();
        $mit->meta = ['cancel_reason' => 'Krank <script>alert(1)</script>'];
        $mailer->queue($mit, 'guest@example.com', new BookingCancelledMail($mit, $type, 'host@example.com'));
        $mailer->queue($mit, 'host@example.com', new BookingCancelledMail($mit, $type, 'host@example.com', forHost: true));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(4, $messages);
        foreach ([0, 1] as $i) {
            $html = $messages[$i]->getOriginalMessage()->getHtmlBody();
            $this->assertStringNotContainsString('Grund:', $html);
            $this->assertStringContainsString('Ende', $html);
        }
        foreach ([2, 3] as $i) {
            $html = $messages[$i]->getOriginalMessage()->getHtmlBody();
            $this->assertStringContainsString('Grund: Krank &lt;script&gt;alert(1)&lt;/script&gt;', $html);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    public function test_declined_request_uses_its_own_template_with_reason_and_booking_link_or_the_plain_fallback(): void
    {
        $this->useBrandSender();
        $booking = $this->booking();
        $type = $booking->eventType;
        $mailer = app(BookingMailer::class);
        $rejected = $booking->replicate();
        $rejected->status = 'rejected';
        $rejected->meta = ['cancel_reason' => "Zu kurzfristig\nTut mir leid <b>"];

        // Without a template the plain texts of the addon go out (subject rejected_mail).
        $mailer->queue($rejected, 'guest@example.com', new BookingCancelledMail($rejected, $type, 'host@example.com'));
        $fallback = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $this->assertSame('Consultation was declined', $fallback->getSubject());

        app('email-templates')->overrides = [
            'booking-rejected' => (object) ['subject' => 'Anfrage {{ event_type }}', 'body' => '<p>Hallo {{ first_name }},</p><p>Grund: {{ reason_text }}</p><p><a href="{{ booking_url }}">Neuen Termin wählen</a></p>'],
        ];
        $mailer->queue($rejected, 'guest@example.com', new BookingCancelledMail($rejected, $type, 'host@example.com'));
        $mail = Mail::mailer('array')->getSymfonyTransport()->messages()[1]->getOriginalMessage();
        $html = $mail->getHtmlBody();
        $this->assertSame('Anfrage Consultation', $mail->getSubject());
        $this->assertStringContainsString('Grund: Zu kurzfristig<br>'."\n".'Tut mir leid &lt;b&gt;', $html, 'Grund escaped, Zeilenumbruch bleibt');
        $this->assertStringContainsString('href="'.route('statamic-booking.native.embed', ['type' => 'consultation']).'"', $html);
    }

    public function test_buttons_need_a_real_web_address_otherwise_the_place_is_text_and_a_missing_first_name_reads_right(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-reminder' => (object) ['subject' => 'Erinnerung', 'body' => '<p>Hello {{ first_name }},</p><p><a href="{{ location_url }}">Zum Zoom-Meeting</a></p><p>Ort: {{ location_text }}</p>'],
        ];
        $booking = $this->booking();
        $booking->update(['name' => '', 'meeting_url' => null]);
        $type = $booking->eventType;
        $mailer = app(BookingMailer::class);

        foreach (['Keplerstraße 25, Frankfurt', 'https://zoom.example.com/j/1'] as $place) {
            $type->update(['location_type' => 'address', 'location_value' => $place]);
            $mailer->queue($booking, 'guest@example.com', new BookingReminderMail($booking->refresh(), $type->refresh()));
        }
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();

        $text = $messages[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringNotContainsString('Zoom-Meeting', $text, 'kein Knopf für eine Adresse');
        $this->assertStringContainsString('Ort: Keplerstraße 25, Frankfurt', $text);
        $this->assertStringContainsString('Hello,', $text, 'ohne Vornamen in en: "Hello,"');

        $url = $messages[1]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('href="https://zoom.example.com/j/1"', $url);
        $this->assertStringNotContainsString('Ort:', $url, 'bei einer Webadresse keine Textzeile');
    }

    public function test_cancel_by_host_stores_the_reason_as_trimmed_text(): void
    {
        $this->useBrandSender();
        $booking = $this->booking();
        $booking->update(['scheduled_at' => now()->addDays(3)]);
        app(BookingService::class)->cancelByHost($booking, '  '.str_repeat('ä', 600).'  ');

        $this->assertSame(str_repeat('ä', 500), $booking->refresh()->meta['cancel_reason']);
    }

    public function test_link_without_target_is_dropped_with_its_paragraph_or_button(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-meeting-link' => (object) ['subject' => 'Link', 'body' => '<p>Hallo</p><p><a href="{{ meeting_url }}">Zum Meeting</a></p><table><tr><td><a href="{{ meeting_url }}">Knopf</a></td></tr></table><ul><li><p>Vorher <a href="{{ meeting_url }}">Vorbereitung</a></p></li><li><p>bleibt</p></li></ul><p>Ende</p>'],
        ];
        $booking = $this->booking();
        $booking->update(['meeting_url' => null]);
        $type = $booking->eventType;
        app(BookingMailer::class)->queue($booking, 'guest@example.com', new MeetingLinkMail($booking, $type, 'host@example.com'));

        $html = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Hallo', $html);
        $this->assertStringContainsString('Ende', $html);
        $this->assertStringNotContainsString('Zum Meeting', $html);
        $this->assertStringNotContainsString('Knopf', $html);
        $this->assertStringNotContainsString('Vorbereitung', $html);
        $this->assertStringNotContainsString('<li></li>', $html);
        $this->assertStringContainsString('<li><p>bleibt</p></li>', $html);
        $this->assertStringNotContainsString('href=""', $html);
    }

    public function test_template_for_one_event_type_wins_and_host_app_adds_placeholders(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-confirmed' => (object) ['subject' => 'Allgemein', 'body' => '<p>allgemein</p>'],
            'booking-confirmed-consultation' => (object) ['subject' => 'Eigene {{ event_type }}', 'body' => '<p>eigene {{ prep_url }} {{ first_name }}</p>'],
        ];
        BookingTemplates::variablesUsing(fn (string $ref, string $kind): array => ['prep_url' => "https://example.com/prep/{$ref}?k={$kind}&x=1"]);
        $booking = $this->booking();
        $booking->eventType->update(['questions' => [['handle' => 'topic', 'label' => 'Your topic', 'type' => 'text']]]);
        $booking->update(['meta' => array_replace($booking->meta, ['answers' => ['topic' => 'Answer']])]);
        $mailer = app(BookingMailer::class);
        $mailer->queue($booking, 'guest@example.com', new BookingConfirmationMail($booking, $booking->eventType, 'host@example.com', null));

        // The same booking in a type without its own template falls back to the shared one.
        $booking->eventType->update(['handle' => 'other']);
        $mailer->queue($booking, 'guest@example.com', new BookingConfirmationMail($booking->refresh(), $booking->eventType, 'host@example.com', null));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $own = $messages[0]->getOriginalMessage();
        $this->assertSame('Eigene Consultation', $own->getSubject());
        $this->assertStringContainsString('eigene https://example.com/prep/abc?k=confirmed&amp;x=1 &lt;Maria&gt;', $own->getHtmlBody());
        $this->assertStringNotContainsString('<dt>', $own->getHtmlBody(), 'A template for one event type carries no automatic answer list.');
        $this->assertSame('Allgemein', $messages[1]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('<dt>Your topic</dt><dd>Answer</dd>', $messages[1]->getOriginalMessage()->getHtmlBody());
        BookingTemplates::variablesUsing(null);
    }

    public function test_group_templates_use_snapshot_settings_and_omit_the_automatic_answers(): void
    {
        $this->useBrandSender();
        $templates = app('email-templates');
        $templates->overrides = [
            'booking-confirmed-consultation' => (object) ['subject' => 'Handle', 'body' => '<p>Handle</p>'],
            'booking-confirmed-gldnr' => (object) ['subject' => 'Group', 'body' => '<p>Group</p>'],
            'booking-confirmed' => (object) ['subject' => 'Shared', 'body' => '<p>Shared</p>'],
        ];
        $booking = $this->booking();
        $type = $booking->eventType;
        $type->update(['mail_group' => 'gldnr', 'questions' => [['handle' => 'topic', 'label' => 'Topic', 'type' => 'text']]]);
        $snapshot = TypeSnapshot::capture($type, 'en');
        $booking->update(['type_snapshot' => $snapshot, 'meta' => $booking->meta + ['answers' => ['topic' => 'Answer']]]);
        $type->update(['mail_group' => null]);

        $send = fn () => app(BookingMailer::class)->queue(
            $booking, 'guest@example.com', new BookingConfirmationMail($booking, $type, 'host@example.com', null),
        );
        $send();
        unset($templates->overrides['booking-confirmed-consultation']);
        $send();

        // A stored null stays empty, while an older snapshot without a group follows the live type.
        $type->update(['mail_group' => 'gldnr']);
        $booking->update(['type_snapshot' => ['mail_group' => null] + $snapshot]);
        $send();
        unset($snapshot['mail_group']);
        $booking->update(['type_snapshot' => $snapshot]);
        $send();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertSame(['Handle', 'Group', 'Shared', 'Group'], $messages->map(fn ($mail) => $mail->getOriginalMessage()->getSubject())->all());
        $this->assertStringNotContainsString('<dt>', $messages[1]->getOriginalMessage()->getHtmlBody());
        $this->assertStringContainsString('<dt>Topic</dt><dd>Answer</dd>', $messages[2]->getOriginalMessage()->getHtmlBody());
    }

    public function test_host_cancellation_falls_back_to_guest_cancellation_at_each_template_level(): void
    {
        $templates = app('email-templates');
        foreach (['cancelled-host-consultation', 'cancelled-consultation', 'cancelled-host-gldnr', 'cancelled-gldnr', 'cancelled-host', 'cancelled'] as $slug) {
            $templates->overrides['booking-'.$slug] = (object) ['subject' => $slug, 'body' => '<p>Cancelled</p>'];
        }

        foreach (array_keys($templates->overrides) as $slug) {
            $template = BookingTemplates::render('cancelled-host', '', [], 'consultation', mailGroup: 'gldnr');
            $this->assertSame(substr($slug, strlen('booking-')), $template['subject'] ?? null);
            $templates->overrides[$slug]->body = ' ';
        }
    }

    public function test_proposed_template_renders_the_escaped_note_and_choice_buttons(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-proposed' => (object) [
                'subject' => 'Alternativen für {{ event_type }}',
                'body' => '<html><body><p>{{ reason_text }}</p><!--booking-extra--></body></html>',
            ],
        ];
        $booking = $this->booking();
        $booking->meta = ['proposals' => ['2026-12-09T10:00:00Z', '2026-12-09T13:00:00Z']];
        $mail = new BookingProposedMail($booking, $booking->eventType, str_repeat('a', 40), 'Hallo <Maria>');
        app(BookingMailer::class)->queue($booking, 'guest@example.com', $mail);

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $this->assertSame('Alternativen für Consultation', $message->getSubject());
        $this->assertStringContainsString('Hallo &lt;Maria&gt;', $message->getHtmlBody());
        foreach ($mail->choices as $choice) {
            $this->assertStringContainsString('href="'.$choice['url'].'"', $message->getHtmlBody());
        }
        $this->assertSame(2, substr_count($message->getHtmlBody(), 'background:#1f2937'));
        $this->assertStringContainsString('href="'.e($mail->declineUrl).'"', $message->getHtmlBody());
    }

    public function test_proposed_template_uses_its_own_buttons_and_removes_the_missing_choice(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-proposed' => (object) [
                'subject' => 'Alternativen',
                'body' => '<html><body><table><tr><td>'
                    .'<p><a class="button" href="{{proposal_1_url}}">{{ proposal_1_text }}</a></p>'
                    .'<p><a class="button" href="{{ proposal_2_url }}">{{ proposal_2_text }}</a></p>'
                    .'<p class="third"><a class="button" href="{{ proposal_3_url }}">{{ proposal_3_text }}</a></p>'
                    .'<p><a href="{{ decline_url }}">Keiner passt</a></p>'
                    .'<!--booking-extra--></td></tr></table></body></html>',
            ],
        ];
        $booking = $this->booking();
        $booking->timezone = 'Europe/Berlin';
        $booking->meta = ['proposals' => ['2026-12-09T10:00:00Z', '2026-12-09T13:00:00Z']];
        $mail = new BookingProposedMail($booking, $booking->eventType, str_repeat('a', 40), '');
        $secondUrl = $mail->choices[1]['url'].'?source=mail&label="second"';
        BookingTemplates::variablesUsing(fn () => ['proposal_2_url' => $secondUrl]);
        app(BookingMailer::class)->queue($booking, 'guest@example.com', $mail);

        $html = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('<table><tr><td>', $html);
        $this->assertSame(2, substr_count($html, 'class="button"'));
        $this->assertSame(3, substr_count($html, '<a '));
        $this->assertStringContainsString('href="'.e($mail->choices[0]['url']).'">'.e($mail->choices[0]['label']).'</a>', $html);
        $this->assertStringContainsString('href="'.e($secondUrl).'">'.e($mail->choices[1]['label']).'</a>', $html);
        $this->assertStringContainsString('href="'.e($mail->declineUrl).'">Keiner passt</a>', $html);
        $this->assertStringNotContainsString('class="third"', $html);
        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringNotContainsString('background:#1f2937', $html);
    }

    public function test_failing_variable_provider_does_not_stop_the_mail(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = ['booking-confirmed' => (object) ['subject' => 'Ok', 'body' => '<p>{{ name }}</p>']];
        BookingTemplates::variablesUsing(fn () => throw new RuntimeException('boom'));
        $booking = $this->booking();
        app(BookingMailer::class)->queue($booking, 'guest@example.com', new BookingConfirmationMail($booking, $booking->eventType, null, null));

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $this->assertSame('Ok', $message->getSubject());
        BookingTemplates::variablesUsing(null);
    }

    public function test_answers_and_host_rows_go_to_the_layout_marker_and_timezone_note_hides_berlin(): void
    {
        $this->useBrandSender();
        app('email-templates')->overrides = [
            'booking-host' => (object) ['subject' => 'Host', 'body' => '<html><body><td>{{ event_type }}{{ timezone_note }}<!--booking-extra--></td><footer>f</footer></body></html>'],
            'booking-cancelled' => (object) ['subject' => 'Gast', 'body' => '<p>gast</p>'],
        ];
        $booking = $this->booking();
        $booking->eventType->update(['questions' => [['handle' => 'topic', 'label' => 'Your topic', 'type' => 'text']]]);
        $booking->update(['meta' => array_replace($booking->meta, ['answers' => ['topic' => 'Answer']]), 'timezone' => 'America/New_York']);
        $mailer = app(BookingMailer::class);
        $mailer->queue($booking, 'host@example.com', new HostNotificationMail($booking, $booking->eventType));
        $booking->status = Booking::STATUS_CANCELLED;
        $mailer->queue($booking, 'host@example.com', new BookingCancelledMail($booking, $booking->eventType, 'host@example.com', false, forHost: true));

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $html = $messages[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Consultation (America/New_York)<dl><dt>Name</dt><dd>&lt;Maria&gt;</dd><dt>Email</dt><dd>guest@example.com</dd>', $html);
        $this->assertStringContainsString('<dt>Your topic</dt><dd>Answer</dd></dl></td><footer>', $html, 'Inside the content cell, before the footer.');
        $this->assertStringNotContainsString('booking-extra', $html);
        // The host's cancellation falls back to the guest template when there is no own one, with the guest rows.
        $this->assertSame('Gast', $messages[1]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('<dt>Name</dt>', $messages[1]->getOriginalMessage()->getHtmlBody());
    }

    private function useBrandSender(): void
    {
        $this->app->instance(SenderIdentityResolver::class, new class implements SenderIdentityResolver
        {
            public function resolve(?int $brandId): SenderIdentity
            {
                return SenderIdentity::of('array', 'bookings@example.com', 'Booking host', 'en');
            }
        });
        config(['queue.default' => 'sync']);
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

<?php

namespace Goldnead\StatamicBooking\Integrations\EmailTemplates;

use Illuminate\Support\Facades\Log;
use Throwable;

class BookingTemplates
{
    /** @var (\Closure(string, string): array<string, string|null>)|null */
    private static ?\Closure $variableProvider = null;

    /**
     * Lets the host app add placeholders that only it knows (a preparation link, say). Called when a mail is rendered
     * with the booking's external id and the kind (`confirmed`, `requested` …); returns `name => value`. The values
     * are escaped like every other placeholder. A throwing provider costs the mail nothing but those placeholders.
     *
     * @param  \Closure(string, string): array<string, string|null>|null  $provider
     */
    public static function variablesUsing(?\Closure $provider): void
    {
        self::$variableProvider = $provider;
    }

    private const FACADE = '\Goldnead\EmailTemplates\Facades\EmailTemplates';

    private const BINDING = 'email-templates.registry';

    /** Placeholders that stand in a link target: only http(s) addresses get through. */
    private const LINK_KEYS = ['meeting_url', 'location_url', 'manage_url', 'booking_url', 'prep_url', 'proposal_1_url', 'proposal_2_url', 'proposal_3_url', 'decline_url'];

    /** Placeholders whose paragraph falls away when the value is empty. */
    private const OPTIONAL_KEYS = ['reason_text', 'location_text'];

    /**
     * Placeholders inserted into the HTML body without e(): none. Every body value goes through e() in
     * interpolate(); only the subject line is plain text and is filled raw, because a mail header is not HTML.
     */
    public const RAW_VARIABLES = [];

    /** Free text with line breaks. */
    private const MULTILINE_KEYS = ['reason_text'];

    public static function register(): void
    {
        if (! class_exists(self::FACADE) || ! app()->bound(self::BINDING)) {
            return;
        }

        $placeholders = [];
        foreach ([
            'name' => 'Maria Beispiel',
            'event_type' => 'Consultation',
            'start_local' => '2026-12-10 14:30 CET',
            'timezone' => 'Europe/Berlin',
            'location' => 'https://example.com/meet',
            'manage_url' => 'https://example.com/manage',
            'first_name' => 'Maria',
            'email' => 'maria@example.com',
            'start_text' => 'Donnerstag, 10. Dezember 2026, 14:30',
            'status' => 'Bestätigt',
            'meeting_url' => 'https://example.com/meet',
            'timezone_note' => '',
            'reason_text' => 'Ich bin an dem Tag leider verhindert.',
            'location_url' => 'https://example.com/meet',
            'location_text' => '',
            'booking_url' => 'https://example.com/booking',
        ] as $key => $example) {
            $placeholders[$key] = ['label' => $key, 'example' => $example];
        }

        $proposalPlaceholders = [];
        $proposalButtons = '';
        for ($number = 1; $number <= 3; $number++) {
            $textKey = "proposal_{$number}_text";
            $urlKey = "proposal_{$number}_url";
            $proposalPlaceholders[$textKey] = ['label' => $textKey, 'example' => 'Freitag, 11. Dezember 2026, '.(13 + $number).':30 (Europe/Berlin)'];
            $proposalPlaceholders[$urlKey] = ['label' => $urlKey, 'example' => "https://example.com/booking/proposal/{$number}"];
            $proposalButtons .= '<p><a href="{{ '.$urlKey.' }}">{{ '.$textKey.' }}</a></p>';
        }
        $proposalPlaceholders['decline_url'] = ['label' => 'decline_url', 'example' => 'https://example.com/booking/decline'];

        try {
            $registry = app(self::BINDING);
            foreach ([
                'confirmed' => 'confirmed',
                'requested' => 'requested',
                'host' => 'host_subject',
                'cancelled' => 'cancelled_mail',
                'cancelled-host' => 'cancelled_mail',
                'rejected' => 'rejected_mail',
                'proposed' => 'proposed_mail',
                'reminder' => 'reminder_subject',
                'meeting-link' => 'meeting_link_subject',
            ] as $kind => $subjectKey) {
                $subject = fn () => __('statamic-booking::native.'.$subjectKey, ['title' => '{{ event_type }}']);
                $registry->register([
                    'slug' => 'booking-'.$kind,
                    'addon' => 'Booking',
                    'title' => $subject,
                    'placeholders' => $kind === 'proposed' ? $placeholders + $proposalPlaceholders : $placeholders,
                    'defaults' => fn () => [
                        'subject' => $subject(),
                        'body' => '<p>{{ name }}</p><p>'.$subject().'</p>'
                            .($kind === 'proposed' ? '' : '<p>{{ start_local }} · {{ timezone }}</p><p>{{ location }}</p>')
                            .(in_array($kind, ['confirmed', 'requested'], true) ? '<p>{{ manage_url }}</p>' : '')
                            .(in_array($kind, ['rejected', 'proposed'], true) ? '<p>{{ reason_text }}</p>' : '')
                            .($kind === 'proposed' ? $proposalButtons.'<p><a href="{{ decline_url }}">'.__('statamic-booking::native.proposal_none').'</a></p>' : '')
                            .($kind === 'rejected' ? '<p><a href="{{ booking_url }}">'.__('statamic-booking::native.proposal_rebook').'</a></p>' : ''),
                    ],
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not register mail templates.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, string|null>  $variables
     * @return array{subject: string, body: string, own: bool, hasProposalButtons: bool}|null
     */
    public static function render(string $kind, string $subject, array $variables, ?string $typeHandle = null, ?string $bookingRef = null): ?array
    {
        $facade = self::FACADE;
        if (! class_exists($facade)) {
            return null;
        }

        try {
            // One template per event type wins over the shared one: `booking-confirmed-<handle>`.
            $template = null;
            $own = false;
            if ($typeHandle !== null && $typeHandle !== '') {
                $candidate = $facade::resolve('booking-'.$kind.'-'.$typeHandle);
                if (is_string($candidate->body ?? null) && trim($candidate->body) !== '') {
                    $template = $candidate;
                    $own = true;
                }
            }
            $template ??= $facade::resolve('booking-'.$kind);
            if (! is_string($template->body ?? null) || trim($template->body) === '') {
                // The host's cancellation mail falls back to the guest's template when nobody wrote its own.
                $template = $kind === 'cancelled-host' ? $facade::resolve('booking-cancelled') : $template;
            }
            if (! is_string($template->body ?? null) || trim($template->body) === '') {
                return null;
            }

            $body = (string) $template->body;
            $hasProposalButtons = $kind === 'proposed' && preg_match('/\{\{\s*proposal_1_url\s*\}\}/', $body) === 1;

            if (self::$variableProvider !== null && $bookingRef !== null) {
                try {
                    $variables = (self::$variableProvider)($bookingRef, $kind) + $variables;
                } catch (Throwable $e) {
                    Log::warning('statamic-booking: mail variable provider failed.', ['template' => $kind, 'exception' => $e->getMessage()]);
                }
            }

            // Only real web addresses go into a link; anything else leaves the placeholder empty.
            foreach (self::LINK_KEYS as $key) {
                if (isset($variables[$key]) && preg_match('#^https?://\S+$#i', trim((string) $variables[$key])) !== 1) {
                    $variables[$key] = '';
                }
            }

            // A paragraph that only exists for an optional value (`Grund: {{ reason_text }}`) goes when the value is empty.
            foreach (self::OPTIONAL_KEYS as $key) {
                if (trim((string) ($variables[$key] ?? '')) === '') {
                    $body = preg_replace('#<p>(?:(?!</p>).)*\{\{\s*'.$key.'\s*\}\}(?:(?!</p>).)*</p>\s*#s', '', $body) ?? $body;
                }
            }

            $html = self::dropLinksWithoutTarget(self::interpolate($body, $variables, true));
            // No first name in a language without a polite stand-in: "Hello ," becomes "Hello,".
            if (array_key_exists('first_name', $variables) && trim((string) $variables['first_name']) === '') {
                $html = preg_replace('/[ \x{00A0}]+,/u', ',', $html) ?? $html;
            }

            return [
                'subject' => self::interpolate(trim($template->subject) ?: $subject, $variables, false),
                'body' => $html,
                // A template written for one event type says everything it wants to say itself.
                'own' => $own,
                'hasProposalButtons' => $hasProposalButtons,
            ];
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not resolve mail template.', ['template' => $kind, 'exception' => $e->getMessage()]);

            return null;
        }
    }

    /** @param array<string, string|null> $variables */
    private static function interpolate(string $text, array $variables, bool $escape): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_][a-z_0-9]*)\s*\}\}/', function (array $match) use ($variables, $escape): string {
            if (! array_key_exists($match[1], $variables)) {
                return $match[0];
            }

            $value = $variables[$match[1]] ?? '';

            // The reason of a cancellation is free text: escaped, line breaks kept.
            return $escape ? (in_array($match[1], self::MULTILINE_KEYS, true) ? nl2br(e($value), false) : e($value)) : $value;
        }, $text) ?? $text;
    }

    /**
     * A link whose placeholder came out empty (no location, no meeting link) would render as a dead link or an
     * empty button. Drop the paragraph or the button table that holds it instead.
     */
    private static function dropLinksWithoutTarget(string $html): string
    {
        $empty = '<a\s[^>]*href=(?:""|\'\')[^>]*>';
        // Remove paragraphs first so a missing paragraph link does not take its layout table with it.
        $html = preg_replace('#<p\b[^>]*>(?:(?!</p>).)*?'.$empty.'.*?</a>(?:(?!</p>).)*?</p>\s*#s', '', $html) ?? $html;
        $html = preg_replace('#<table(?:(?!<table|</table>).)*?'.$empty.'.*?</a>(?:(?!<table|</table>).)*?</table>\s*#s', '', $html) ?? $html;

        // A list item that only held such a paragraph is empty now.
        return preg_replace('#<li>\s*</li>\s*#', '', $html) ?? $html;
    }
}

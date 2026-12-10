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
        ] as $key => $example) {
            $placeholders[$key] = ['label' => $key, 'example' => $example];
        }

        try {
            $registry = app(self::BINDING);
            foreach ([
                'confirmed' => 'confirmed',
                'requested' => 'requested',
                'host' => 'host_subject',
                'cancelled' => 'cancelled_mail',
                'cancelled-host' => 'cancelled_mail',
                'reminder' => 'reminder_subject',
                'meeting-link' => 'meeting_link_subject',
            ] as $kind => $subjectKey) {
                $subject = fn () => __('statamic-booking::native.'.$subjectKey, ['title' => '{{ event_type }}']);
                $registry->register([
                    'slug' => 'booking-'.$kind,
                    'addon' => 'Booking',
                    'title' => $subject,
                    'placeholders' => $placeholders,
                    'defaults' => fn () => [
                        'subject' => $subject(),
                        'body' => '<p>{{ name }}</p><p>'.$subject().'</p><p>{{ start_local }} · {{ timezone }}</p><p>{{ location }}</p>'
                            .(in_array($kind, ['confirmed', 'requested'], true) ? '<p>{{ manage_url }}</p>' : ''),
                    ],
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not register mail templates.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, string|null>  $variables
     * @return array{subject: string, body: string, own: bool}|null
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

            // A paragraph that only exists for an optional value (`Grund: {{ reason_text }}`) goes when the value is empty.
            $body = (string) $template->body;
            if (trim((string) ($variables['reason_text'] ?? '')) === '') {
                $body = preg_replace('#<p>(?:(?!</p>).)*\{\{\s*reason_text\s*\}\}(?:(?!</p>).)*</p>\s*#s', '', $body) ?? $body;
            }

            if (self::$variableProvider !== null && $bookingRef !== null) {
                try {
                    $variables = (self::$variableProvider)($bookingRef, $kind) + $variables;
                } catch (Throwable $e) {
                    Log::warning('statamic-booking: mail variable provider failed.', ['template' => $kind, 'exception' => $e->getMessage()]);
                }
            }

            return [
                'subject' => self::interpolate(trim($template->subject) ?: $subject, $variables, false),
                'body' => self::dropLinksWithoutTarget(self::interpolate($body, $variables, true)),
                // A template written for one event type says everything it wants to say itself.
                'own' => $own,
            ];
        } catch (Throwable $e) {
            Log::warning('statamic-booking: could not resolve mail template.', ['template' => $kind, 'exception' => $e->getMessage()]);

            return null;
        }
    }

    /** @param array<string, string|null> $variables */
    private static function interpolate(string $text, array $variables, bool $escape): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $match) use ($variables, $escape): string {
            if (! array_key_exists($match[1], $variables)) {
                return $match[0];
            }

            $value = $variables[$match[1]] ?? '';

            return $escape ? e($value) : $value;
        }, $text) ?? $text;
    }

    /**
     * A link whose placeholder came out empty (no location, no meeting link) would render as a dead link or an
     * empty button. Drop the paragraph or the button table that holds it instead.
     */
    private static function dropLinksWithoutTarget(string $html): string
    {
        $empty = '<a\s[^>]*href=(?:""|\'\')[^>]*>';
        $html = preg_replace('#<table(?:(?!<table|</table>).)*?'.$empty.'.*?</a>(?:(?!<table|</table>).)*?</table>\s*#s', '', $html) ?? $html;

        return preg_replace('#<p>(?:(?!</p>).)*?'.$empty.'.*?</a>(?:(?!</p>).)*?</p>\s*#s', '', $html) ?? $html;
    }
}

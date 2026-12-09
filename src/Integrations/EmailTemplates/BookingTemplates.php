<?php

namespace Goldnead\StatamicBooking\Integrations\EmailTemplates;

use Illuminate\Support\Facades\Log;
use Throwable;

class BookingTemplates
{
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
     * @return array{subject: string, body: string}|null
     */
    public static function render(string $kind, string $subject, array $variables): ?array
    {
        $facade = self::FACADE;
        if (! class_exists($facade)) {
            return null;
        }

        try {
            $template = $facade::resolve('booking-'.$kind);
            if (! is_string($template->body ?? null) || trim($template->body) === '') {
                return null;
            }

            return [
                'subject' => self::interpolate(trim($template->subject) ?: $subject, $variables, false),
                'body' => self::interpolate($template->body, $variables, true),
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
}

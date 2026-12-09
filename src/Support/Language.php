<?php

namespace Goldnead\StatamicBooking\Support;

use Closure;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Locale;

/**
 * Which language a guest-facing text is written in.
 *
 * One rule for every surface (pages, mails, calendar entries): a booking keeps the language it was made in
 * (`type_snapshot.language`), a booking in the making takes the language of its event type, an event type
 * without one takes the application locale. Only languages this package ships (or an application publishes
 * under `lang/vendor/statamic-booking`) are accepted, so a value from a query string or a form field
 * can never select anything else.
 */
final class Language
{
    public const FALLBACK = 'de';

    /** @var list<string>|null */
    private static ?array $available = null;

    /** @return list<string> Language codes with a translation folder, sorted. */
    public static function available(): array
    {
        if (self::$available === null) {
            $folders = [__DIR__.'/../../lang', function_exists('lang_path') ? lang_path('vendor/statamic-booking') : ''];
            $codes = [];
            foreach ($folders as $folder) {
                foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $entry) {
                    if (preg_match('/\A[a-z]{2,3}\z/D', $entry) === 1 && is_dir($folder.'/'.$entry)) {
                        $codes[$entry] = true;
                    }
                }
            }
            $codes = array_keys($codes);
            sort($codes);
            self::$available = $codes;
        }

        return self::$available;
    }

    /** For tests that add or remove a language folder. */
    public static function flush(): void
    {
        self::$available = null;
    }

    /** `de-DE`, `de_DE` and `DE` all become `de`; anything we have no translation for becomes null. */
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 35) {
            return null;
        }

        $code = strtolower(explode('-', str_replace('_', '-', trim($value)))[0]);

        return in_array($code, self::available(), true) ? $code : null;
    }

    /** The language of an event type: its own setting, else the application locale, else German. */
    public static function forType(?EventType $type): string
    {
        return self::normalize($type?->language) ?? self::normalize(app()->getLocale()) ?? self::FALLBACK;
    }

    /** A language the guest or the page asked for (tag parameter, `?lang=`, form field), checked against the shipped ones. */
    public static function forNew(?EventType $type, mixed $requested = null): string
    {
        return self::normalize($requested) ?? self::forType($type);
    }

    /** The language a booking was made in; bookings from before the snapshot know only their event type. */
    public static function forBooking(Booking $booking): string
    {
        return self::normalize($booking->snapshotLanguage()) ?? self::forType($booking->eventType);
    }

    /** @return array<string, string> code => name of the language in that language ("Deutsch", "English"). */
    public static function names(): array
    {
        $names = [];
        foreach (self::available() as $code) {
            $name = class_exists(Locale::class) ? Locale::getDisplayLanguage($code, $code) : '';
            $names[$code] = $name === '' || $name === $code ? strtoupper($code) : mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
        }

        return $names;
    }

    /**
     * Runs the callback with the application locale set, and puts the old one back, also after an exception
     * (a queue worker keeps its locale between jobs).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function within(string $language, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($language);

        try {
            return $callback();
        } finally {
            app()->setLocale($previous);
        }
    }
}

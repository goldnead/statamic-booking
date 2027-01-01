<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PickerAssetController
{
    private const TYPES = [
        'picker.js' => 'text/javascript; charset=UTF-8',
        'picker.css' => 'text/css; charset=UTF-8',
        'calendar.js' => 'text/javascript; charset=UTF-8',
        'calendar.css' => 'text/css; charset=UTF-8',
        'embed.js' => 'text/javascript; charset=UTF-8',
        'embed-frame.js' => 'text/javascript; charset=UTF-8',
        'booking-options.js' => 'text/javascript; charset=UTF-8',
        // Geist (OFL, see geist-LICENSE.txt), loaded by picker.css for `?font=geist`.
        'geist-latin-wght-normal.woff2' => 'font/woff2',
        'geist-latin-ext-wght-normal.woff2' => 'font/woff2',
    ];

    public function __invoke(Request $request, string $file): BinaryFileResponse|Response
    {
        abort_unless(isset(self::TYPES[$file]), 404);

        // embed.js und embed-frame.js werden auf fremden Seiten ohne Versions-URL
        // eingebunden: kurze Laufzeit mit ETag statt immutable.
        $external = in_array($file, ['embed.js', 'embed-frame.js'], true);
        $headers = [
            'Content-Type' => self::TYPES[$file],
            'Cache-Control' => $external ? 'public, max-age=3600' : ($file === 'booking-options.js'
                ? 'public, max-age=0, must-revalidate'
                : 'public, max-age=31536000, immutable'),
        ];
        if ($file === 'embed.js') {
            $labels = [];
            foreach (Language::available() as $language) {
                $labels[$language] = [
                    'title' => __('statamic-booking::native.embed_title', [], $language),
                    'close' => __('statamic-booking::native.embed_close', [], $language),
                ];
            }

            $source = @file_get_contents(self::path($file));
            $placeholder = '/* localized labels */ {}';
            if ($source === false || ! str_contains($source, $placeholder)) {
                report(new RuntimeException('statamic-booking: embed.js is unreadable or lacks its label placeholder.'));
                abort(500);
            }

            return self::conditional($request, str_replace($placeholder, json_encode($labels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $source), $headers);
        }

        if ($external) {
            $source = @file_get_contents(self::path($file));
            if ($source === false) {
                report(new RuntimeException('statamic-booking: '.$file.' is unreadable.'));
                abort(500);
            }

            return self::conditional($request, $source, $headers);
        }

        return response()->file(self::path($file), $headers);
    }

    /** @param array<string, string> $headers */
    private static function conditional(Request $request, string $body, array $headers): Response
    {
        $etag = '"'.hash('sha256', $body).'"';
        $headers['ETag'] = $etag;
        if (in_array($etag, array_map('trim', explode(',', (string) $request->header('If-None-Match'))), true)) {
            return response('', 304, $headers);
        }

        return response($body, 200, $headers);
    }

    public static function url(string $file): string
    {
        $version = $file === 'embed.js'
            ? max(filemtime(self::path($file)), ...array_map(
                fn (string $language) => max(
                    (int) @filemtime(__DIR__.'/../../../../lang/'.$language.'/native.php'),
                    (int) @filemtime(lang_path('vendor/statamic-booking/'.$language.'/native.php')),
                ),
                Language::available(),
            ))
            : filemtime(self::path($file));

        return route('statamic-booking.native.assets', ['file' => $file, 'v' => $version]);
    }

    /** Nur fuer Tests: anderes Verzeichnis statt resources/dist-front. */
    public static ?string $directory = null;

    private static function path(string $file): string
    {
        return (self::$directory ?? __DIR__.'/../../../../resources/dist-front').'/'.$file;
    }
}

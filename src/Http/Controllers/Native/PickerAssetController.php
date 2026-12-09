<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Illuminate\Http\Response;
use Illuminate\Support\Js;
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
    ];

    public function __invoke(string $file): BinaryFileResponse|Response
    {
        abort_unless(isset(self::TYPES[$file]), 404);

        $headers = [
            'Content-Type' => self::TYPES[$file],
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ];
        if ($file === 'embed.js') {
            $labels = [];
            foreach (['de', 'en'] as $language) {
                $labels[$language] = [
                    'title' => __('statamic-booking::native.embed_title', [], $language),
                    'close' => __('statamic-booking::native.embed_close', [], $language),
                ];
            }

            return response(str_replace('/* localized labels */ {}', Js::encode($labels), file_get_contents(self::path($file)) ?: ''), 200, $headers);
        }

        return response()->file(self::path($file), $headers);
    }

    public static function url(string $file): string
    {
        $version = $file === 'embed.js'
            ? max(filemtime(self::path($file)), filemtime(__DIR__.'/../../../../lang/de/native.php'), filemtime(__DIR__.'/../../../../lang/en/native.php'))
            : filemtime(self::path($file));

        return route('statamic-booking.native.assets', ['file' => $file, 'v' => $version]);
    }

    private static function path(string $file): string
    {
        return __DIR__.'/../../../../resources/dist-front/'.$file;
    }
}

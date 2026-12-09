<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PickerAssetController
{
    private const TYPES = [
        'picker.js' => 'text/javascript; charset=UTF-8',
        'picker.css' => 'text/css; charset=UTF-8',
        'calendar.js' => 'text/javascript; charset=UTF-8',
        'calendar.css' => 'text/css; charset=UTF-8',
        'booking-options.js' => 'text/javascript; charset=UTF-8',
    ];

    public function __invoke(string $file): BinaryFileResponse
    {
        abort_unless(isset(self::TYPES[$file]), 404);

        return response()->file(self::path($file), [
            'Content-Type' => self::TYPES[$file],
            'Cache-Control' => $file === 'booking-options.js'
                ? 'public, max-age=0, must-revalidate'
                : 'public, max-age=31536000, immutable',
        ]);
    }

    public static function url(string $file): string
    {
        return route('statamic-booking.native.assets', ['file' => $file, 'v' => filemtime(self::path($file))]);
    }

    private static function path(string $file): string
    {
        return __DIR__.'/../../../../resources/dist-front/'.$file;
    }
}

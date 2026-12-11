<?php

namespace Goldnead\StatamicBooking\Support;

final class BookingRedirect
{
    public static function isRelativePath(string $url): bool
    {
        return str_starts_with($url, '/')
            && ! str_starts_with($url, '//')
            && ! str_contains($url, '\\')
            && ! preg_match('/[\x00-\x1F\x7F]/', $url)
            && mb_strlen($url) <= 2048;
    }
}

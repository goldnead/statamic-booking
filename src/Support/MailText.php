<?php

namespace Goldnead\StatamicBooking\Support;

/**
 * Text a guest typed, made safe to print inside a Markdown mail view.
 *
 * The mail views are Markdown, so a name like `[Click here](https://evil.test)`
 * becomes a working link in the mail the host receives, and that mail comes from
 * the host's own address. The result goes into the view with `{!! !!}`: it is
 * already HTML-safe and Markdown-safe, and the view must not encode it again.
 *
 * Square brackets are written as entities rather than with a backslash because
 * Laravel's Markdown renderer removes `\[` again before it converts the text.
 */
final class MailText
{
    public static function markdown(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $escaped = strtr($text, [
            '\\' => '\\\\',
            '`' => '\\`',
            '*' => '\\*',
            '_' => '\\_',
            '(' => '\\(',
            ')' => '\\)',
            '#' => '\\#',
            '!' => '\\!',
            '|' => '\\|',
            '~' => '\\~',
            '[' => '&#91;',
            ']' => '&#93;',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
        ]);

        // The renderer turns bare addresses into links; a zero-width space breaks them up.
        $escaped = (string) preg_replace(['~://~', '~\bwww\.~i'], [":\u{200B}//", "www\u{200B}."], $escaped);

        // A line that starts like a list, a rule or a heading underline.
        return (string) preg_replace(
            ['/^([ \t]*)([-+=])/m', '/^([ \t]*)(\d+)([.)])/m'],
            ['$1\\\\$2', '$1$2\\\\$3'],
            $escaped,
        );
    }
}

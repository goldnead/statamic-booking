<?php

namespace Goldnead\StatamicBooking\Http\Middleware;

use Closure;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the guest-facing routes (booking form, embed, single-use link, manage page) into one language
 * for the whole request, so every text a controller or a view makes is in it:
 *
 *  - a booking's own routes (`manage/{token}/...`) use the language the booking was made in (its snapshot);
 *  - a single-use link and the event type routes use the language of the event type;
 *  - `?lang=en` (or the `language` field of the booking form) picks one of the shipped languages instead
 *    on event type routes. Anything else is ignored, so a value from outside never selects a folder.
 *
 * With no event type language set, nothing changes: the application locale stays.
 */
final class GuestLanguage
{
    private const PREVIOUS = 'statamic-booking.previous-locale';

    public function handle(Request $request, Closure $next): Response
    {
        $language = $this->resolve($request);

        if ($language !== null && $language !== app()->getLocale()) {
            $request->attributes->set(self::PREVIOUS, app()->getLocale());
            app()->setLocale($language);
        }

        return $next($request);
    }

    /** The locale goes back when the response is out, so a long-lived worker does not keep a guest's language. */
    public function terminate(Request $request, Response $response): void
    {
        $previous = $request->attributes->get(self::PREVIOUS);
        if (is_string($previous)) {
            app()->setLocale($previous);
        }
    }

    private function resolve(Request $request): ?string
    {
        $route = $request->route();
        $token = $route->parameter('token');
        $handle = $route->parameter('type');
        $requested = $request->query('lang', $request->input('language'));

        if (is_string($token) && $route->getName() === 'statamic-booking.native.once') {
            $link = SingleLink::forToken($token)->with('eventType')->first();

            return Language::normalize($requested) ?? Language::normalize($link?->eventType?->language);
        }

        if (is_string($token)) {
            $booking = Booking::query()->where('token_hash', hash('sha256', $token))->first();

            return $booking === null ? null : Language::normalize($booking->snapshotLanguage()) ?? Language::normalize($booking->eventType?->language);
        }

        if (is_string($handle)) {
            return Language::normalize($requested) ?? Language::normalize(EventType::query()->where('handle', $handle)->value('language'));
        }

        return Language::normalize($requested);
    }
}

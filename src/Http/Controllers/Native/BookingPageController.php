<?php

namespace Goldnead\StatamicBooking\Http\Controllers\Native;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\Picker;
use Goldnead\StatamicBooking\Support\Language;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class BookingPageController
{
    private const PROOF_PURPOSE = 'statamic-booking-embed';

    private const PROOF_MINUTES = 30;

    /** `?font=` of the embed. BookingGeist is declared in picker.css and shipped with the addon. */
    private const FONTS = [
        'system' => '1rem/1.5 system-ui, sans-serif',
        'geist' => '1rem/1.5 BookingGeist, system-ui, sans-serif',
    ];

    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex',
    ];

    public function __construct(private readonly Picker $picker) {}

    public function embed(Request $request, string $type): Response
    {
        return $this->page($request, $this->activeType($type), self::embedHeaders());
    }

    public function submitEmbed(Request $request, string $type, BookingController $bookings): HttpResponse
    {
        $event = $this->activeType($type);
        $headers = self::embedHeaders();
        $json = $request->expectsJson();
        $request->headers->set('Accept', 'application/json');

        $nonce = $this->redeemProof($request->input('_embed_proof'), $event);
        if ($nonce === null) {
            $result = response()->json(['message' => __('statamic-booking::native.embed_form_expired')], 419);
        } else {
            try {
                $result = $bookings->book($request, $type);
            } catch (ValidationException $e) {
                $result = response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            }
            // Ein Fehlversuch (Validierung, Slot belegt) verbraucht den Nachweis nicht.
            if ($result->getStatusCode() >= 300) {
                $this->restoreNonce($nonce);
            }
        }

        if ($json || ! $result instanceof JsonResponse) {
            return $result->withHeaders($headers);
        }

        $data = $result->getData(true);

        return $this->page($request, $event, $headers, status: $result->status(), result: $data);
    }

    public function once(Request $request, string $token): Response
    {
        $link = SingleLink::forToken($token)->with('eventType')->first();
        if ($link === null) {
            return response('', 404, self::PRIVATE_HEADERS);
        }

        $status = $link->status(CarbonImmutable::now());
        if ($status !== 'open') {
            return self::gone(__('statamic-booking::native.once_'.$status));
        }
        if ($link->eventType === null || ! $link->eventType->active) {
            return response('', 404, self::PRIVATE_HEADERS);
        }

        return $this->page($request, $link->eventType, self::PRIVATE_HEADERS + [
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ], $token);
    }

    public static function gone(string $message): Response
    {
        return response()->view('statamic-booking::native.embed', [
            'title' => __('statamic-booking::native.once_title'),
            'locale' => str_replace('_', '-', app()->getLocale()),
            'css' => PickerAssetController::url('picker.css'),
            'gone' => $message,
        ], 410, self::PRIVATE_HEADERS);
    }

    private function activeType(string $handle): EventType
    {
        return EventType::query()->where('handle', $handle)->where('active', true)->firstOrFail();
    }

    /** @return array<string, string> */
    private static function embedHeaders(): array
    {
        $origins = [];
        foreach ((array) config('statamic-booking.native.embed.allowed_origins', []) as $origin) {
            if ($origin === '*' || (is_string($origin) && self::validOrigin($origin))) {
                $origins[] = $origin;
            } else {
                Log::warning('statamic-booking: invalid native embed origin ignored.');
            }
        }

        // https://www.w3.org/TR/CSP3/#directive-frame-ancestors
        return self::PRIVATE_HEADERS + [
            'Content-Security-Policy' => implode(' ', array_unique(["frame-ancestors 'self'", ...$origins])),
        ];
    }

    private static function validOrigin(string $origin): bool
    {
        if (! preg_match('~\Ahttps?://(?<host>[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::(?<port>[0-9]{1,5}))?\z~i', $origin, $parts)) {
            return false;
        }

        $port = (int) ($parts['port'] ?? 1);
        $host = $parts['host'];

        return $port >= 1 && $port <= 65535 && (Str::startsWith($host, '[')
            ? filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false);
    }

    /**
     * Der Formularnachweis ist eine Bot-Huerde, kein CSRF-Schutz: die Embed-Route hat
     * absichtlich weder Session noch Cookie, ein fremdes Formular kann sich also immer
     * einen frischen Nachweis holen. Schutz vor Missbrauch sind Throttle, Honeypot,
     * `max_open_per_email` und die Slot-Sperre. Der Nachweis ist an die Terminart
     * gebunden, laeuft nach 30 Minuten ab und ist (bei einem Cache-Treiber) nur einmal
     * nach erfolgreicher Buchung einloesbar.
     */
    private function issueProof(EventType $event): string
    {
        $nonce = Str::random(24);
        try {
            if (! Cache::add(self::nonceKey($nonce), 1, now()->addMinutes(self::PROOF_MINUTES))) {
                $nonce = '';
            }
        } catch (Throwable $e) {
            // Ohne nutzbaren Cache-Treiber geht die Buchung weiter, nur ohne Einmal-Nonce.
            report($e);
            $nonce = '';
        }

        return Crypt::encryptString(implode(':', [self::PROOF_PURPOSE, $event->id, now()->addMinutes(self::PROOF_MINUTES)->timestamp, $nonce]));
    }

    /** @return string|null Nonce (leer ohne Cache) bei gueltigem Nachweis, sonst null */
    private function redeemProof(mixed $proof, EventType $event): ?string
    {
        if (! is_string($proof) || strlen($proof) > 1024) {
            return null;
        }

        try {
            $parts = explode(':', Crypt::decryptString($proof), 4);
        } catch (DecryptException) {
            return null;
        }

        if (count($parts) !== 4 || $parts[0] !== self::PROOF_PURPOSE || $parts[1] !== (string) $event->id || (int) $parts[2] < now()->timestamp) {
            return null;
        }

        $nonce = $parts[3];
        if ($nonce === '') {
            return '';
        }

        try {
            return Cache::pull(self::nonceKey($nonce)) === null ? null : $nonce;
        } catch (Throwable $e) {
            report($e);

            return '';
        }
    }

    private function restoreNonce(string $nonce): void
    {
        if ($nonce === '') {
            return;
        }

        try {
            Cache::put(self::nonceKey($nonce), 1, now()->addMinutes(self::PROOF_MINUTES));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function nonceKey(string $nonce): string
    {
        return 'statamic-booking:embed-proof:'.$nonce;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $result
     */
    private function page(Request $request, EventType $event, array $headers, ?string $once = null, int $status = 200, array $result = []): Response
    {
        $embedded = $once === null;
        $params = $embedded ? ['type' => $event->handle] : ['token' => $once];
        $colors = [];
        foreach (['accent', 'text', 'bg'] as $name) {
            $color = $request->query($name);
            if ($embedded && is_string($color) && preg_match('/\A(?:[a-f0-9]{3}|[a-f0-9]{6})\z/i', $color)) {
                $colors[$name] = $params[$name] = $color;
            }
        }
        // Same rule as the colours: the value lands in CSS, so only an exact match is taken over.
        $look = [];
        $radius = $request->query('radius');
        if ($embedded && is_string($radius) && preg_match('/\A(?:1?\d|2[0-4])\z/', $radius)) {
            $params['radius'] = $radius;
            $look['radius'] = $radius.'px';
        }
        $font = $request->query('font');
        if ($embedded && is_string($font) && isset(self::FONTS[$font])) {
            $params['font'] = $font;
            $look['font'] = self::FONTS[$font];
        }
        $showTitle = ! ($embedded && $request->query('title') === '0');
        if (! $showTitle) {
            $params['title'] = '0';
        }
        $parent = $request->query('parent');
        if ($embedded && is_string($parent) && self::validOrigin($parent)) {
            $params['parent'] = $parent;
        }

        // `?lang=` picks one of the shipped languages for this page; month links and the form action keep it.
        $lang = Language::normalize($request->query('lang'));
        if ($embedded && $lang !== null) {
            $params['lang'] = $lang;
        }

        // The embed shows the month calendar unless `?view=list` asks for the list of days and times (any other value: calendar).
        // The single-use link page keeps the list.
        $calendar = $embedded && $request->query('view') !== 'list';
        if ($embedded && ! $calendar) {
            $params['view'] = 'list';
        }
        $duration = $request->input('duration', $request->query('booking_duration'));
        $route = $embedded ? 'statamic-booking.native.embed' : 'statamic-booking.native.once';
        if ($calendar) {
            $view = $this->picker->calendar($event, app()->getLocale(), [$request->query('booking_month')], false, $duration, $request->query('booking_day'));
            // The page chrome comes from picker.css, the calendar adds its own sheet.
            $view['extraCss'] = $view['css'];
            $view['css'] = PickerAssetController::url('picker.css');
            if ($view['selected'] !== null) {
                $params['booking_day'] = $view['selected'];
            }
            $embedLink = fn (string $month, ?string $day = null) => route($route, array_diff_key($params, ['booking_day' => 1]) + ['booking_month' => $month] + ($day !== null ? ['booking_day' => $day] : []));
        } else {
            $view = $this->picker->data($event, app()->getLocale(), month: $request->query('booking_month', ''), duration: $duration);
            $embedLink = null;
        }
        $month = $view['first']->startOfMonth();
        $pageUrl = fn (CarbonImmutable $date) => route($route, $params + ['booking_month' => $date->format('Y-m')]);
        $proof = $embedded && ($status >= 300 || $result === []) ? $this->issueProof($event) : null;
        $inputs = $embedded && $request->isMethod('POST') ? $request->only(['name', 'email', 'start', 'answers']) : null;

        return response()->view('statamic-booking::native.embed', $view + [
            'title' => $event->title,
            'class' => '',
            'colors' => $colors,
            'look' => $look,
            'showTitle' => $showTitle,
            'embedded' => $embedded,
            'parentOrigin' => $params['parent'] ?? '',
            'frameJs' => $embedded ? PickerAssetController::url('embed-frame.js') : null,
            'monthLabel' => $month->locale($view['locale'])->isoFormat('MMMM YYYY'),
            'calendarView' => $calendar,
            'embedLink' => $embedLink,
            'previousMonth' => ! $calendar && $month > $view['today']->startOfMonth() ? $pageUrl($month->subMonth()) : null,
            'nextMonth' => ! $calendar && $view['last'] < $view['limit'] ? $pageUrl($month->addMonth()) : null,
            // Where the duration form (a GET form) goes: this page, whatever request it is the answer to.
            'durationAction' => route($route, $embedded ? ['type' => $event->handle] : ['token' => $once]),
            'embedAction' => $embedded ? route('statamic-booking.native.embed.submit', $params + ['booking_month' => $month->format('Y-m')]) : null,
            'embedProof' => $proof,
            'once' => $once,
            'pickerInput' => $inputs,
            'pickerErrors' => new MessageBag($result['errors'] ?? []),
            'bookingResult' => $status < 300 ? $result : [],
            'bookingError' => $status >= 400 && empty($result['errors']) ? ($result['message'] ?? null) : null,
        ], $status, $headers);
    }
}

<?php

use Goldnead\StatamicBooking\Http\Controllers\Native\BookingController;
use Goldnead\StatamicBooking\Http\Controllers\Native\BookingPageController;
use Goldnead\StatamicBooking\Http\Controllers\Native\CalendarSubscriptionFeedController;
use Goldnead\StatamicBooking\Http\Controllers\Native\PickerAssetController;
use Goldnead\StatamicBooking\Http\Controllers\WebhookController;
use Goldnead\StatamicBooking\Http\Middleware\GuestLanguage;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
 * CSRF is dropped: the caller is a server, not a browser, and it authenticates
 * with an HMAC signature over the raw body — a stronger proof than a session
 * token, and the only one a provider can give.
 */
Route::post('/!/statamic-booking/{endpoint}', WebhookController::class)
    // Named limiter, not an inline value: an inline `throttle:60,1` is baked in
    // by `route:cache`, so raising the limit after an incident would need a
    // cache clear nobody remembers. The limiter resolves per request.
    ->middleware(['throttle:statamic-booking'])
    ->withoutMiddleware([
        // Drei Namen, nicht einer. In Laravel 12/13 steht in der `web`-Gruppe
        // `PreventRequestForgery`; `VerifyCsrfToken` ist dessen **Unterklasse**,
        // und `Router::resolveMiddleware()` entfernt nur, was Unterklasse des
        // Ausgeschlossenen ist — die Unterklasse auszuschliessen entfernt die
        // Oberklasse also nicht. Die Prüfung bleibt stehen, der Anbieter
        // schickt kein Token, und jede echte Zustellung endet mit 419.
        //
        // Im Testlauf ist das unsichtbar: `PreventRequestForgery::handle()`
        // steigt bei `runningUnitTests()` sofort aus. Deshalb prüft ein Test
        // die aufgesammelte Middleware-Liste statt eine Anfrage.
        //
        // Dieselben drei Namen schliesst Statamic selbst aus
        // (`vendor/statamic/cms/routes/web.php:106`).
        'App\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    ])
    ->where('endpoint', '[A-Za-z0-9_-]+')
    ->name('statamic-booking.webhook');

Route::prefix('/!/statamic-booking/native')
    ->name('statamic-booking.native.')
    ->middleware(['throttle:statamic-booking', GuestLanguage::class])
    ->controller(BookingController::class)
    ->group(function (): void {
        Route::get('{type}/slots', 'slots')->name('slots');
        Route::get('{type}/days', 'days')->name('days');
        Route::post('{type}/book', 'book')->middleware('throttle:statamic-booking-book')->name('book');
        Route::get('once/{token}', [BookingPageController::class, 'once'])->where('token', '[A-Za-z0-9]{40}')->name('once');
        Route::get('booked', 'booked')->name('booked');
        Route::get('manage/{token}', 'manage')->where('token', '[A-Za-z0-9]{40}')->name('manage');
        Route::get('manage/{token}/proposal/{choice}', 'confirmProposal')->where(['token' => '[A-Za-z0-9]{40}', 'choice' => '[0-2]'])->name('confirm-proposal');
        Route::post('manage/{token}/proposal/{choice}', 'acceptProposal')->where(['token' => '[A-Za-z0-9]{40}', 'choice' => '[0-2]'])->name('accept-proposal');
        Route::get('manage/{token}/decline-proposals', 'confirmDeclineProposals')->where('token', '[A-Za-z0-9]{40}')->name('confirm-decline-proposals');
        Route::post('manage/{token}/decline-proposals', 'declineProposals')->where('token', '[A-Za-z0-9]{40}')->name('decline-proposals');
        Route::get('manage/{token}/cancel', 'confirmCancellation')->where('token', '[A-Za-z0-9]{40}')->name('confirm-cancellation');
        Route::post('manage/{token}/cancel', 'cancel')->where('token', '[A-Za-z0-9]{40}')->name('cancel');
        Route::post('manage/{token}/reschedule', 'reschedule')->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:statamic-booking-book')->name('reschedule');
    });

// Das Embed prüft beim POST seinen eigenen zeitlich begrenzten Formularnachweis.
// So bleibt es mit und ohne JavaScript unabhängig von Drittanbieter-Cookies.
Route::prefix('/!/statamic-booking/native/embed')
    ->name('statamic-booking.native.')
    ->controller(BookingPageController::class)
    ->middleware(['throttle:statamic-booking', GuestLanguage::class])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        'App\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
    ])
    ->group(function (): void {
        Route::get('{type}', 'embed')->name('embed');
        Route::post('{type}/submit', 'submitEmbed')->middleware('throttle:statamic-booking-book')->name('embed.submit');
    });

Route::get('/!/statamic-booking/native/assets/{file}', PickerAssetController::class)
    ->whereIn('file', ['picker.js', 'picker.css', 'calendar.js', 'calendar.css', 'booking-options.js', 'embed.js', 'embed-frame.js', 'geist-latin-wght-normal.woff2', 'geist-latin-ext-wght-normal.woff2'])
    ->name('statamic-booking.native.assets');

Route::middleware('throttle:statamic-booking')->group(function (): void {
    Route::get('/!/statamic-booking/feed/{token}.ics', CalendarSubscriptionFeedController::class)
        ->where('token', '[A-Za-z0-9]{40}')
        ->name('statamic-booking.feed');
});

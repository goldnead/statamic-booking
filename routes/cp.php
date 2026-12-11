<?php

use Goldnead\StatamicBooking\Http\Controllers\Cp\AccountHostController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\AgendaController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\AvailabilityController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\BookingActionController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\CalDavController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\CalendarsController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\ConnectedCalendarsController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\EventTypesController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\GoogleController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\HostsController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\MicrosoftController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\SetupActionController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\SingleLinksController;
use Illuminate\Support\Facades\Route;

Route::prefix('booking')->name('booking.')->group(function () {
    Route::middleware('can:access bookings utility')->group(function () {
        Route::get('agenda', [AgendaController::class, 'index'])->name('agenda');
        Route::get('agenda/events', [AgendaController::class, 'events'])->name('agenda.events');
        Route::get('agenda/bookings/{booking}', [AgendaController::class, 'booking'])->whereNumber('booking')->name('agenda.booking');
        Route::get('agenda/sessions/{session}', [AgendaController::class, 'session'])->whereNumber('session')->name('agenda.session');
    });

    Route::middleware(['can:access bookings utility', 'can:manage bookings'])->group(function () {
        Route::post('agenda/sessions/{session}/cancel', [AgendaController::class, 'cancelSession'])->whereNumber('session')->name('agenda.session.cancel');
        Route::get('bookings/{booking}/proposal-slots', [BookingActionController::class, 'proposalSlots'])->whereNumber('booking')->name('bookings.proposal-slots');
        Route::post('bookings/actions', [BookingActionController::class, 'run'])->name('bookings.actions');
        Route::post('bookings/actions/list', [BookingActionController::class, 'bulkActions']);
    });

    Route::middleware('can:manage booking setup')->group(function () {
        Route::get('availability', [AvailabilityController::class, 'index'])->name('availability');
        Route::patch('availability', [AvailabilityController::class, 'update']);
        Route::post('feed/regenerate', [AvailabilityController::class, 'regenerateFeed'])->name('feed.regenerate');

        Route::prefix('single-links')->name('single-links.')->controller(SingleLinksController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::delete('{link}', 'destroy')->whereNumber('link')->name('destroy');
        });

        Route::get('connected', [ConnectedCalendarsController::class, 'index'])->name('connected.index');
        Route::delete('connected/{provider}/{account}', [ConnectedCalendarsController::class, 'disconnect'])
            ->whereIn('provider', ['google', 'microsoft', 'caldav'])->whereNumber('account')->name('connected.disconnect');

        foreach (['google' => GoogleController::class, 'microsoft' => MicrosoftController::class] as $path => $controller) {
            Route::prefix($path)->name($path.'.')->controller($controller)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('connect', 'connect')->name('connect');
                Route::get('callback', 'callback')->name('callback');
                Route::patch('/', 'update')->name('update');
                Route::post('resync', 'resync')->name('resync');
                Route::post('{account}/calendars/refresh', 'refreshCalendars')->whereNumber('account')->name('calendars.refresh');
                Route::delete('{account}', 'disconnect')->whereNumber('account')->name('disconnect');
            });
        }

        // CalDAV has no browser sign-in: the account is added with a form (user name and app password).
        Route::prefix('caldav')->name('caldav.')->controller(CalDavController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/', 'update')->name('update');
            Route::post('resync', 'resync')->name('resync');
            Route::post('{account}/calendars/refresh', 'refreshCalendars')->whereNumber('account')->name('calendars.refresh');
            Route::delete('{account}', 'disconnect')->whereNumber('account')->name('disconnect');
        });

        // Which host an external calendar account belongs to (the same on all three provider pages).
        Route::patch('accounts/{provider}/{account}/host', [AccountHostController::class, 'update'])
            ->whereIn('provider', ['google', 'microsoft', 'caldav'])->whereNumber('account')->name('accounts.host');

        foreach (['event-types' => EventTypesController::class, 'calendars' => CalendarsController::class, 'hosts' => HostsController::class] as $path => $controller) {
            Route::prefix($path)->name($path.'.')->group(function () use ($controller) {
                Route::get('/', [$controller, 'index'])->name('index');
                Route::get('create', [$controller, 'create'])->name('create');
                Route::post('/', [$controller, 'store'])->name('store');
                Route::post('actions', [SetupActionController::class, 'run'])->name('actions');
                Route::post('actions/list', [SetupActionController::class, 'bulkActions'])->name('actions.list');
                Route::get('{record}/edit', [$controller, 'edit'])->name('edit');
                Route::patch('{record}', [$controller, 'update'])->name('update');
            });
        }
    });
});

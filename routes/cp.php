<?php

use Goldnead\StatamicBooking\Http\Controllers\Cp\AgendaController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\AvailabilityController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\BookingActionController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\CalendarsController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\EventTypesController;
use Goldnead\StatamicBooking\Http\Controllers\Cp\SetupActionController;
use Illuminate\Support\Facades\Route;

Route::prefix('booking')->name('booking.')->group(function () {
    Route::middleware('can:access bookings utility')->group(function () {
        Route::get('agenda', [AgendaController::class, 'index'])->name('agenda');
        Route::get('agenda/events', [AgendaController::class, 'events'])->name('agenda.events');
        Route::get('agenda/bookings/{booking}', [AgendaController::class, 'booking'])->whereNumber('booking')->name('agenda.booking');
    });

    Route::middleware(['can:access bookings utility', 'can:manage bookings'])->group(function () {
        Route::post('bookings/actions', [BookingActionController::class, 'run'])->name('bookings.actions');
        Route::post('bookings/actions/list', [BookingActionController::class, 'bulkActions']);
    });

    Route::middleware('can:manage booking setup')->group(function () {
        Route::get('availability', [AvailabilityController::class, 'index'])->name('availability');
        Route::patch('availability', [AvailabilityController::class, 'update']);

        foreach (['event-types' => EventTypesController::class, 'calendars' => CalendarsController::class] as $path => $controller) {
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

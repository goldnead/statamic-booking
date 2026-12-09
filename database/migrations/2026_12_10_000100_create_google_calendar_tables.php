<?php

use Goldnead\StatamicBooking\Models\GoogleCalendarEntry;
use Goldnead\StatamicBooking\Models\GoogleConnection;
use Goldnead\StatamicBooking\Models\GoogleEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ein Google-Konto je Zeile, beliebig viele je Seite (es gibt einen Gastgeber, Schedule id 1).
        Schema::create((new GoogleConnection)->getTable(), function (Blueprint $table) {
            $table->id();
            // Die Adresse des Kontos (die Kennung seines Hauptkalenders), nur zur Anzeige.
            $table->string('email')->nullable();
            // Beide Token verschluesselt (Cast `encrypted`), darum `text`.
            $table->text('access_token')->nullable();
            $table->dateTime('access_expires_at')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('scope')->nullable();
            // connected | reauth_required
            $table->string('status', 24)->default('connected');
            $table->string('last_error', 500)->nullable();
            $table->string('write_error', 500)->nullable();
            $table->dateTime('write_failed_at')->nullable();
            $table->dateTime('connected_at')->nullable();
            $table->timestamps();
        });

        // Die Kalender eines Kontos, wie Google sie auflistet. `read_busy` waehlt, welche beim
        // Belegt-Pruefen mitzaehlen; `is_target` ist der eine Kalender, in den Buchungen geschrieben werden.
        Schema::create((new GoogleCalendarEntry)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('google_id')->index();
            $table->string('calendar_id');
            $table->string('summary')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('writable')->default(false);
            $table->boolean('read_busy')->default(false);
            $table->boolean('is_target')->default(false);
            $table->json('busy')->nullable();
            $table->dateTime('fetched_at')->nullable();
            $table->dateTime('attempted_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->unique(['google_id', 'calendar_id']);
        });

        // Welches Ereignis in Google zu welcher Buchung gehoert. Eigene Tabelle
        // statt `bookings.meta`: der Job laeuft nach dem Commit und darf nicht mit
        // anderen Schreibern derselben Buchungszeile um das JSON streiten.
        Schema::create((new GoogleEvent)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('booking_external_id', 64)->unique();
            // Das Konto, in dessen Kalender das Ereignis liegt (der Zielkalender kann spaeter wechseln).
            $table->unsignedBigInteger('google_id')->nullable();
            $table->string('google_event_id', 64);
            $table->string('calendar_id');
            $table->string('state_hash', 40);
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new GoogleEvent)->getTable());
        Schema::dropIfExists((new GoogleCalendarEntry)->getTable());
        Schema::dropIfExists((new GoogleConnection)->getTable());
    }
};

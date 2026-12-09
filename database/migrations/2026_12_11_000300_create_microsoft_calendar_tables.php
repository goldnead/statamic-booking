<?php

use Goldnead\StatamicBooking\Models\MicrosoftCalendarEntry;
use Goldnead\StatamicBooking\Models\MicrosoftConnection;
use Goldnead\StatamicBooking\Models\MicrosoftEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';

        // Ein Microsoft-Konto je Zeile, beliebig viele je Seite (es gibt einen Gastgeber, Schedule id 1).
        Schema::create((new MicrosoftConnection)->getTable(), function (Blueprint $table) use ($mysql) {
            $table->id();
            // Graph /me identifiziert das Konto auch nach einer Änderung der Mailadresse.
            $id = $table->string('graph_user_id')->unique();
            if ($mysql) {
                $id->collation('utf8mb4_bin');
            }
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

        // Die Kalender eines Kontos, wie Microsoft sie auflistet. `read_busy` waehlt, welche beim
        // Belegt-Pruefen mitzaehlen; `is_target` ist der eine Kalender, in den Buchungen geschrieben werden.
        Schema::create((new MicrosoftCalendarEntry)->getTable(), function (Blueprint $table) use ($mysql) {
            $table->id();
            $table->unsignedBigInteger('microsoft_id')->index();
            $table->foreign('microsoft_id')->references('id')->on((new MicrosoftConnection)->getTable())->cascadeOnDelete();
            $id = $table->string('calendar_id');
            if ($mysql) {
                $id->collation('utf8mb4_bin');
            }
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
            // Expliziter, kurzer Name: der generierte (Tabellenpraefix + Spalten) sprengt mit einem langen
            // Praefix die 64 Zeichen von MySQL; der Hash haelt ihn je Tabelle eindeutig (SQLite: global).
            $table->unique(['microsoft_id', 'calendar_id'], 'booking_ms_cal_'.substr(sha1((new MicrosoftCalendarEntry)->getTable()), 0, 12).'_unique');
        });

        // Welches Ereignis in Microsoft zu welcher Buchung gehoert. Eigene Tabelle
        // statt `bookings.meta`: der Job laeuft nach dem Commit und darf nicht mit
        // anderen Schreibern derselben Buchungszeile um das JSON streiten.
        Schema::create((new MicrosoftEvent)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('booking_external_id', 64)->unique();
            // Das Konto, in dessen Kalender das Ereignis liegt (der Zielkalender kann spaeter wechseln).
            $table->unsignedBigInteger('microsoft_id')->index();
            $table->foreign('microsoft_id')->references('id')->on((new MicrosoftConnection)->getTable())->cascadeOnDelete();
            $table->string('microsoft_event_id', 512)->nullable();
            $table->uuid('transaction_id');
            // Bleibt bis zur bestätigten Anlage erhalten, damit ein Retry denselben POST sendet.
            $table->mediumText('pending_payload')->nullable();
            $table->string('calendar_id');
            $table->string('state_hash', 40);
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new MicrosoftEvent)->getTable());
        Schema::dropIfExists((new MicrosoftCalendarEntry)->getTable());
        Schema::dropIfExists((new MicrosoftConnection)->getTable());
    }
};

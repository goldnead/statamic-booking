<?php

use Goldnead\StatamicBooking\Models\CalDavCalendarEntry;
use Goldnead\StatamicBooking\Models\CalDavConnection;
use Goldnead\StatamicBooking\Models\CalDavEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';

        // Ein CalDAV-Konto je Zeile (iCloud, Fastmail, Nextcloud, eigener Server), beliebig viele je Seite.
        Schema::create((new CalDavConnection)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('label')->nullable();
            $table->string('server_url', 500);
            $table->string('username');
            // Das (App-)Passwort, verschluesselt (Cast `encrypted`), darum `text`.
            $table->text('password')->nullable();
            // Ergebnis der Entdeckung (RFC 5397 / RFC 4791 Abschnitt 6.2.1), nur zur Anzeige und zum Neustart.
            $table->string('principal_url', 1000)->nullable();
            $table->string('home_url', 1000)->nullable();
            // connected | reauth_required
            $table->string('status', 24)->default('connected');
            $table->string('last_error', 500)->nullable();
            $table->string('write_error', 500)->nullable();
            $table->dateTime('write_failed_at')->nullable();
            $table->dateTime('connected_at')->nullable();
            $table->timestamps();
        });

        // Die Kalender eines Kontos. `read_busy` waehlt, welche beim Belegt-Pruefen mitzaehlen;
        // `is_target` ist der eine Kalender, in den Buchungen geschrieben werden.
        Schema::create((new CalDavCalendarEntry)->getTable(), function (Blueprint $table) use ($mysql) {
            $table->id();
            $table->unsignedBigInteger('caldav_id')->index();
            $table->foreign('caldav_id')->references('id')->on((new CalDavConnection)->getTable())->cascadeOnDelete();
            $url = $table->string('url', 500);
            if ($mysql) {
                $url->collation('utf8mb4_bin');
            }
            $table->string('summary')->nullable();
            $table->boolean('writable')->default(false);
            $table->boolean('read_busy')->default(false);
            $table->boolean('is_target')->default(false);
            $table->json('busy')->nullable();
            $table->dateTime('fetched_at')->nullable();
            $table->dateTime('attempted_at')->nullable();
            $table->string('last_error', 500)->nullable();
            // getctag (oder sync-token): unveraendert und gleiches Fenster heisst, der Abruf entfaellt.
            $table->string('ctag', 255)->nullable();
            $table->dateTime('window_to')->nullable();
            $table->timestamps();
            $table->unique(['caldav_id', 'url']);
        });

        // Welches Ereignis auf dem Server zu welcher Buchung gehoert. Eigene Tabelle statt `bookings.meta`
        // (der Job laeuft nach dem Commit und darf nicht um dasselbe JSON streiten).
        Schema::create((new CalDavEvent)->getTable(), function (Blueprint $table) {
            $table->id();
            $table->string('booking_external_id', 64)->unique();
            $table->unsignedBigInteger('caldav_id')->index();
            $table->foreign('caldav_id')->references('id')->on((new CalDavConnection)->getTable())->cascadeOnDelete();
            $table->string('calendar_url', 500);
            // iCalendar-UID, aus der Buchung abgeleitet (ein Retry erzeugt nie ein zweites Ereignis).
            $table->string('uid', 255);
            $table->string('href', 1000);
            $table->string('etag', 255)->nullable();
            $table->string('state_hash', 40);
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new CalDavEvent)->getTable());
        Schema::dropIfExists((new CalDavCalendarEntry)->getTable());
        Schema::dropIfExists((new CalDavConnection)->getTable());
    }
};

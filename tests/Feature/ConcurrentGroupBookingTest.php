<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\GroupSession;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Der letzte Platz einer Gruppe unter echter Gleichzeitigkeit (Muster: ConcurrentBookingTest).
 *
 * Verbindung A haelt die Sperre in einer offenen Transaktion, Verbindung B (`booking_b`, Wartezeit eine Sekunde)
 * ist der zweite Besucher. Das Warten laeuft im Server. Ohne Test-Transaktion, damit B die Daten sieht; was der
 * Test schreibt, raeumt tearDown weg. Braucht MySQL (SQLite ignoriert FOR UPDATE): sonst uebersprungen.
 */
class ConcurrentGroupBookingTest extends TestCase
{
    private const B = 'booking_b';

    private EventType $type;

    private BookingService $service;

    protected function setUp(): void
    {
        if (env('DB_DRIVER', 'sqlite') !== 'mysql') {
            $this->markTestSkipped('Braucht echte Zeilensperren und zwei Verbindungen: laeuft nur gegen MySQL (DB_DRIVER=mysql, phpunit.mysql.xml).');
        }

        parent::setUp();

        config([
            'database.connections.'.self::B => $this->databaseConnectionConfig(),
            'statamic-booking.native.host_email' => 'host@example.com',
            'app.url' => 'http://localhost',
        ]);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));

        Schedule::current()->update(['timezone' => 'UTC', 'weekly' => ['tue' => [['09:00', '17:00']]]]);
        $this->type = EventType::create([
            'handle' => 'chorprobe', 'title' => 'Chorprobe', 'kind' => EventType::KIND_GROUP, 'capacity' => 2,
            'duration_minutes' => 60, 'slot_interval_minutes' => 60, 'location_value' => 'https://meeting.example.com',
        ]);
        $this->service = app(BookingService::class);
        DB::connection(self::B)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    public function beginDatabaseTransaction()
    {
        // Absichtlich leer, siehe Klassenkommentar.
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            return;
        }

        $a = DB::connection();
        while ($a->transactionLevel() > 0) {
            $a->rollBack();
        }
        DB::purge(self::B);

        DB::table(Booking::tableName())->delete();
        DB::table((new GroupSession)->getTable())->delete();
        DB::table((new EventType)->getTable())->delete();
        DB::table((new Schedule)->getTable())->delete();

        parent::tearDown();
    }

    private function slot(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-08T10:00:00Z');
    }

    private function guest(string $email): array
    {
        return ['name' => 'Gast', 'email' => $email, 'timezone' => 'UTC'];
    }

    /** @return mixed Was $work liefert, ausgefuehrt als zweiter Besucher auf Verbindung B. */
    private function asVisitorOnB(callable $work): mixed
    {
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::B);

        try {
            return $work(EventType::query()->findOrFail($this->type->id));
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    /** @return array{0: Throwable, 1: float} */
    private function failureOnB(callable $work): array
    {
        $started = hrtime(true);

        try {
            $this->asVisitorOnB($work);
        } catch (Throwable $e) {
            return [$e, (hrtime(true) - $started) / 1e9];
        }

        $this->fail('Verbindung B hat gebucht, obwohl A die Sperre haelt: Ueberbuchung moeglich.');
    }

    private function seatsOnB(): int
    {
        return DB::connection(self::B)->table(Booking::tableName())->where('event_type_id', $this->type->id)->count();
    }

    private function sessionsOnB(): int
    {
        return DB::connection(self::B)->table((new GroupSession)->getTable())->count();
    }

    public function test_the_last_seat_goes_to_one_guest_and_the_other_connection_waits_and_then_gets_slot_taken(): void
    {
        // Ein Platz ist schon vergeben und committet.
        $this->service->book($this->type, $this->slot(), $this->guest('erster@example.com'));
        $this->assertSame(1, $this->seatsOnB());

        // A nimmt den letzten Platz, ohne zu committen.
        DB::beginTransaction();
        $last = $this->service->book($this->type, $this->slot(), $this->guest('zweiter@example.com'));
        $this->assertSame(Booking::STATUS_BOOKED, $last['booking']->status);

        // B wartet an der Sperre und schreibt nichts: der Platz ist fuer B weder frei noch sichtbar vergeben.
        [$e, $waited] = $this->failureOnB(function (EventType $type): void {
            $this->service->book($type, $this->slot(), $this->guest('dritter@example.com'));
        });
        $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        $this->assertGreaterThanOrEqual(0.9, $waited, 'B hat nicht gewartet, die Sperre griff nicht.');
        $this->assertSame(1, $this->seatsOnB(), 'Eine nicht committete Buchung ist fuer B unsichtbar.');

        // A gibt frei: jetzt sieht B die Sitzung voll und bekommt keinen Platz.
        DB::commit();
        $this->assertSame(2, $this->seatsOnB());

        try {
            $this->asVisitorOnB(fn (EventType $type) => $this->service->book($type, $this->slot(), $this->guest('dritter@example.com')));
            $this->fail('Der dritte Gast hat einen Platz bekommen, obwohl die Sitzung voll ist.');
        } catch (SlotTakenException) {
            $this->assertSame(2, $this->seatsOnB(), 'Genau zwei Plaetze, nicht mehr.');
            $this->assertSame(1, $this->sessionsOnB());
        }
    }

    public function test_a_seat_that_is_left_is_booked_by_the_other_connection_once_the_first_has_committed(): void
    {
        DB::beginTransaction();
        $this->service->book($this->type, $this->slot(), $this->guest('erster@example.com'));
        DB::commit();

        $second = $this->asVisitorOnB(fn (EventType $type) => $this->service->book($type, $this->slot(), $this->guest('zweiter@example.com')));

        $this->assertSame(Booking::STATUS_BOOKED, $second['booking']->status);
        $this->assertSame(2, $this->seatsOnB());
        $this->assertSame(1, $this->sessionsOnB(), 'Beide Gaeste teilen eine Sitzung.');
    }

    public function test_two_first_guests_cannot_open_two_sessions_for_the_same_start(): void
    {
        // A legt die Sitzung an, ohne zu committen. B versucht dieselbe Zeile direkt (am Buchungsweg vorbei):
        // der Unique-Index laesst B warten, statt eine zweite Sitzung zu erzeugen.
        DB::beginTransaction();
        $this->service->book($this->type, $this->slot(), $this->guest('erster@example.com'));

        $row = [
            'event_type_id' => $this->type->id, 'host_id' => $this->type->resolveHost()->id,
            'starts_at' => $this->slot()->format('Y-m-d H:i:s'), 'capacity' => 2, 'status' => 'open',
            'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
        ];
        try {
            DB::connection(self::B)->table((new GroupSession)->getTable())->insert($row);
            $this->fail('B hat eine zweite Sitzung fuer denselben Start angelegt.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        }

        DB::commit();

        try {
            DB::connection(self::B)->table((new GroupSession)->getTable())->insert($row);
            $this->fail('Der Unique-Index hat die zweite Sitzung nicht abgewiesen.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('Duplicate entry', $e->getMessage());
        }
        $this->assertSame(1, $this->sessionsOnB());
    }
}

<?php

namespace Goldnead\StatamicBooking\Tests\Feature;

use Carbon\CarbonImmutable;
use Goldnead\StatamicBooking\Models\Booking;
use Goldnead\StatamicBooking\Models\EventType;
use Goldnead\StatamicBooking\Models\Schedule;
use Goldnead\StatamicBooking\Models\SingleLink;
use Goldnead\StatamicBooking\Native\BookingService;
use Goldnead\StatamicBooking\Native\SingleLinkUnavailableException;
use Goldnead\StatamicBooking\Native\SlotTakenException;
use Goldnead\StatamicBooking\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Throwable;

/**
 * Doppelbuchungsschutz unter echter Gleichzeitigkeit.
 *
 * `BookingService::book()` serialisiert ueber `Schedule::lockCurrent()`
 * (`SELECT ... FOR UPDATE` auf die Schedule-Zeile id=1). SQLite ignoriert
 * `FOR UPDATE` und sperrt stattdessen Schreiber. Die drei Tests zur
 * Schedule-Zeilensperre brauchen MySQL. Der Einmal-Link-Test läuft zusätzlich
 * mit zwei SQLite-Verbindungen auf dieselbe In-Memory-Datenbank.
 *
 * Aufbau: Verbindung A ist die Standardverbindung des Tests und haelt die
 * Sperre in einer offenen Transaktion. Verbindung B (`booking_b`) ist eine
 * zweite, eigene Datenbankverbindung mit `innodb_lock_wait_timeout = 1`; sie
 * stellt die Anfrage des zweiten Besuchers. Das Warten laeuft im Server, deshalb
 * braucht es keinen zweiten Prozess: B bleibt haengen und scheitert nach einer
 * Sekunde mit "Lock wait timeout exceeded", statt zu buchen.
 *
 * RefreshDatabase wuerde den ganzen Test in eine Transaktion auf A legen, die
 * Daten waeren fuer B unsichtbar und A haelt dann keine eigene Sperre. Diese
 * Klasse beginnt deshalb keine Test-Transaktion, committet ihre Daten und
 * raeumt sie im tearDown selbst weg.
 */
class ConcurrentBookingTest extends TestCase
{
    private const GUEST = ['name' => 'Maria', 'email' => 'maria@example.com', 'timezone' => 'Europe/Berlin'];

    private const OTHER_GUEST = ['name' => 'Jonas', 'email' => 'jonas@example.com', 'timezone' => 'Europe/Berlin'];

    private const B = 'booking_b';

    /** Der einzige Test, der auch unter SQLite laeuft (zwei Verbindungen auf eine Memory-DB). */
    private const SQLITE_TEST = 'test_two_connections_cannot_redeem_the_same_link_even_for_different_slots';

    private EventType $type;

    private BookingService $service;

    private bool $sqlite = false;

    protected function setUp(): void
    {
        if (env('DB_DRIVER', 'sqlite') !== 'mysql') {
            // Eine Umbenennung darf den Test nicht still ueberspringen lassen: laut fehlschlagen.
            if (! method_exists($this, self::SQLITE_TEST)) {
                throw new LogicException('SQLITE_TEST verweist auf keine Testmethode mehr: '.self::SQLITE_TEST);
            }
            if ($this->name() !== self::SQLITE_TEST) {
                $this->markTestSkipped('Braucht echte Zeilensperren und zwei Verbindungen: laeuft nur gegen MySQL (DB_DRIVER=mysql, phpunit.mysql.xml). SQLite ignoriert FOR UPDATE.');
            }
            $this->sqlite = true;
            $this->schemaWasChanged();
        }

        parent::setUp();

        config([
            'database.connections.'.self::B => $this->databaseConnectionConfig(),
            'statamic-booking.native.host_email' => 'host@example.com',
            'app.url' => 'http://localhost',
        ]);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-07T08:00:00Z'));

        Schedule::current()->update(['weekly' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
        ]]);
        $this->type = EventType::create([
            'handle' => 'beratung',
            'title' => 'Erstgespraech',
            'duration_minutes' => 30,
            'min_notice_minutes' => 60,
            'slot_interval_minutes' => 15,
            'location_value' => 'https://meeting.example.com',
        ]);
        $this->service = app(BookingService::class);

        // Kurzer Timeout nur fuer B: wer die Sperre nicht bekommt, soll nach einer
        // Sekunde scheitern und nicht die Standard-50 abwarten.
        if (! $this->sqlite) {
            DB::connection(self::B)->statement('SET SESSION innodb_lock_wait_timeout = 1');
        }
    }

    protected function databaseConnectionConfig(): array
    {
        $config = parent::databaseConnectionConfig();
        if ($this->sqlite) {
            $config['database'] = 'file:booking_link_concurrency?mode=memory&cache=shared';
        }

        return $config;
    }

    /**
     * Ohne Test-Transaktion bleibt alles stehen, was der Test schreibt.
     */
    public function beginDatabaseTransaction()
    {
        // Absichtlich leer, siehe Klassenkommentar.
    }

    protected function tearDown(): void
    {
        // Uebersprungen, bevor die Anwendung hochkam: nichts abzubauen.
        if ($this->app === null) {
            return;
        }

        $a = DB::connection();
        while ($a->transactionLevel() > 0) {
            $a->rollBack();
        }
        DB::purge(self::B);

        DB::table(Booking::tableName())->delete();
        DB::table((new EventType)->getTable())->delete();
        DB::table((new Schedule)->getTable())->delete();

        parent::tearDown();

        if ($this->sqlite) {
            $this->schemaWasChanged();
        }
    }

    private function slot(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-08T10:00:00Z');
    }

    /**
     * Fuehrt $work als zweiter Besucher auf Verbindung B aus: Standardverbindung
     * umgestellt, Modelle neu geladen (ein bereits geladenes Modell bliebe an A
     * gebunden).
     *
     * @template T
     *
     * @param  callable(EventType): T  $work
     * @return T
     */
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

    /**
     * @return array{0: Throwable, 1: float} die Ausnahme und die Wartezeit in Sekunden
     */
    private function failureOnB(callable $work): array
    {
        $started = hrtime(true);

        try {
            $this->asVisitorOnB($work);
        } catch (Throwable $e) {
            return [$e, (hrtime(true) - $started) / 1e9];
        }

        $this->fail('Verbindung B hat gebucht, obwohl A die Schedule-Sperre haelt: Doppelbuchung moeglich.');
    }

    private function bookingsOnB(): int
    {
        return DB::connection(self::B)->table(Booking::tableName())->where('event_type_id', $this->type->id)->count();
    }

    private function holdScheduleLockOnA(): void
    {
        DB::beginTransaction();
        Schedule::lockCurrent();
    }

    public function test_second_connection_waits_on_the_schedule_lock_instead_of_booking(): void
    {
        $this->holdScheduleLockOnA();

        // Die Sperre selbst: B kommt an die Zeile nicht heran.
        [$e, $waited] = $this->failureOnB(function (): void {
            DB::transaction(fn () => Schedule::lockCurrent());
        });
        $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        $this->assertGreaterThanOrEqual(0.9, $waited, 'B hat nicht gewartet, die Sperre griff nicht.');

        // Der ganze Buchungsweg: B bleibt haengen und schreibt nichts.
        [$e, $waited] = $this->failureOnB(function (EventType $type): void {
            $this->service->book($type, $this->slot(), self::OTHER_GUEST);
        });
        $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        $this->assertGreaterThanOrEqual(0.9, $waited);
        $this->assertSame(0, $this->bookingsOnB());

        DB::rollBack();
    }

    public function test_second_connection_gets_slot_taken_once_the_first_has_booked_and_committed(): void
    {
        $this->holdScheduleLockOnA();
        $first = $this->service->book($this->type, $this->slot(), self::GUEST);
        $this->assertSame(Booking::STATUS_BOOKED, $first['booking']->status);

        // A hat gebucht, aber noch nicht committet: B sieht davon nichts und darf
        // trotzdem nicht buchen, sondern wartet an der Sperre.
        [$e] = $this->failureOnB(function (EventType $type): void {
            $this->service->book($type, $this->slot(), self::OTHER_GUEST);
        });
        $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        $this->assertSame(0, $this->bookingsOnB(), 'Eine nicht committete Buchung ist fuer B unsichtbar.');

        // A gibt frei. Jetzt kommt B durch die Sperre und muss den Termin als vergeben sehen.
        DB::commit();
        $this->assertSame(1, $this->bookingsOnB());

        $this->expectException(SlotTakenException::class);

        try {
            $this->asVisitorOnB(fn (EventType $type) => $this->service->book($type, $this->slot(), self::OTHER_GUEST));
        } finally {
            $this->assertSame(1, $this->bookingsOnB(), 'Es darf genau eine Buchung fuer den Termin geben.');
        }
    }

    public function test_second_connection_can_book_a_different_slot_after_the_lock_is_released(): void
    {
        $this->holdScheduleLockOnA();
        $this->service->book($this->type, $this->slot(), self::GUEST);
        DB::commit();

        $second = $this->asVisitorOnB(fn (EventType $type) => $this->service->book($type, $this->slot()->addHour(), self::OTHER_GUEST));

        $this->assertSame(Booking::STATUS_BOOKED, $second['booking']->status);
        $this->assertSame(2, $this->bookingsOnB());
    }

    public function test_two_connections_cannot_redeem_the_same_link_even_for_different_slots(): void
    {
        $link = SingleLink::issue($this->type->id);
        $token = $link->token;
        $this->holdScheduleLockOnA();
        $first = $this->service->book($this->type, $this->slot(), self::GUEST, once: $token);

        $second = fn (EventType $type) => $this->service->book($type, $this->slot()->addHour(), self::OTHER_GUEST, once: $token);
        [$failure, $waited] = $this->failureOnB($second);
        if ($this->sqlite) {
            $this->assertStringContainsString('database table is locked', $failure->getMessage());
        } else {
            $this->assertStringContainsString('Lock wait timeout exceeded', $failure->getMessage());
            $this->assertGreaterThanOrEqual(0.9, $waited);
            $this->assertSame(0, $this->bookingsOnB());
        }

        DB::commit();
        try {
            $this->expectException(SingleLinkUnavailableException::class);
            $this->asVisitorOnB($second);
        } finally {
            $this->assertSame(1, $this->bookingsOnB());
            $this->assertSame($first['booking']->external_id, $link->refresh()->booking_external_id);
        }
    }
}

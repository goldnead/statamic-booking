<?php

namespace Goldnead\StatamicBooking\Tests;

use Goldnead\StatamicBooking\ServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Testing\TestResponse;

use function Orchestra\Testbench\load_migration_paths;

use Statamic\Providers\StatamicServiceProvider;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;
    use RefreshDatabase;

    /**
     * Ein Test, der Tabellen anlegt, loescht oder umbenennt, setzt das auf true.
     * Unter MySQL committet DDL implizit: was der Test am Schema aendert,
     * ueberlebt das Zurueckrollen von RefreshDatabase. Ein migrate:fresh vor
     * und nach dem Test haelt die anderen davon frei. Unter SQLite im
     * Arbeitsspeicher kostet es nichts.
     */
    protected bool $changesSchema = false;

    protected string $addonServiceProvider = ServiceProvider::class;

    /** Hierhin gehen roles.yaml und groups.yaml dieses Tests; tearDown entfernt sie wieder. */
    private ?string $usersDirectory = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->databaseConnectionConfig());
        $app['config']->set('statamic.system.multisite', false);

        // Rollen und Gruppen liegen in YAML-Dateien. Standard sind die Dateien
        // im Testbench-Skeleton unter vendor/, an die jeder Lauf anhaengt und
        // die nichts leert. Statamic baut je Rolle einen Stache-Index, die
        // Suite wurde mit jedem Lauf langsamer. Ein eigenes Verzeichnis je Test
        // haelt sie auf der Geschwindigkeit des ersten Laufs.
        $this->usersDirectory = sys_get_temp_dir().'/booking-tests-'.getmypid().'-'.uniqid();
        $app['config']->set('statamic.users.repositories.file.paths.roles', $this->usersDirectory.'/roles.yaml');
        $app['config']->set('statamic.users.repositories.file.paths.groups', $this->usersDirectory.'/groups.yaml');
    }

    /**
     * Statamics Liste plus brand-context, das die Einstellungs-Schicht stellt
     * und vor diesem Addon booten muss.
     */
    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);

        array_splice(
            $providers,
            (int) array_search(StatamicServiceProvider::class, $providers, true) + 1,
            0,
            [\Goldnead\BrandContext\ServiceProvider::class]
        );

        return $providers;
    }

    protected function setUp(): void
    {
        // Vor parent::setUp(), denn dort laeuft RefreshDatabase: nur so beginnt
        // dieser Test mit einem frisch migrierten Schema.
        if ($this->changesSchema) {
            $this->schemaWasChanged();
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->changesSchema) {
            $this->schemaWasChanged();
        }

        if ($this->usersDirectory !== null && is_dir($this->usersDirectory)) {
            (new Filesystem)->deleteDirectory($this->usersDirectory);
        }
    }

    /**
     * Die Tabellen des Addons und der Marken-Schicht.
     *
     * Dieser Haken, nicht setUp(): Testbench fuehrt RefreshDatabase in
     * parent::setUp() aus, und ein loadMigrationsFrom() danach migriert die
     * Pfade fuer diesen einen Test noch einmal, rollt sie im tearDown zurueck
     * und setzt dabei das "migriert"-Flag von RefreshDatabase zurueck. Jeder
     * Test wuerde zu einem kompletten migrate:fresh, unter MySQL minutenlang.
     * load_migration_paths() meldet die Pfade nur an; migriert wird einmal je
     * Prozess.
     *
     * Die Marken-Tabelle braucht die Einstellungs-Schicht: ohne sie kann sie
     * keine Marke aufloesen und weigert sich zu speichern.
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [
            __DIR__.'/../database/migrations',
            __DIR__.'/../vendor/goldnead/statamic-brand-context/database/migrations',
        ]);
    }

    /**
     * Markiert die Datenbank als nicht migriert: der naechste Test fuehrt
     * migrate:fresh aus. Vor parent::setUp() aufgerufen, gilt es schon fuer
     * den eigenen Test.
     */
    protected function schemaWasChanged(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    /**
     * Nach DDL mitten im Test: unter MySQL hat sie die aeussere Transaktion von
     * RefreshDatabase committet, Laravel zaehlt sie aber weiter als offen. Der
     * naechste Savepoint scheitert dann mit "SAVEPOINT trans2 does not exist",
     * und alles, was der Test danach schreibt, bliebe stehen. Neu beginnen, damit
     * der Rest des Tests wieder zurueckgerollt wird. Was vor der DDL geschrieben
     * wurde, ist committet: die DDL deshalb an den Anfang des Tests legen.
     */
    protected function restartTransaction(): void
    {
        $connection = $this->app['db']->connection();

        // SQLite committet bei DDL nichts: die Transaktion laeuft noch, und ein
        // Zurueckrollen wuerde die frisch angelegten Tabellen wieder wegnehmen.
        if ($connection->getPdo()->inTransaction()) {
            return;
        }

        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $connection->beginTransaction();
    }

    /**
     * SQLite im Arbeitsspeicher als Vorgabe, damit die Suite ohne Aufbau
     * laeuft. Mit `DB_DRIVER=mysql` (phpunit.mysql.xml) dieselbe Suite gegen
     * einen echten MySQL-Server: Sperren (`lockForUpdate`), Transaktionen und
     * UTC-Zeiten prueft SQLite nicht wirklich.
     *
     * @return array<string, mixed>
     */
    protected function databaseConnectionConfig(): array
    {
        if (env('DB_DRIVER', 'sqlite') !== 'mysql') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ];
        }

        return [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'booking_test'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }

    /**
     * A signed delivery, the way the provider makes one.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function deliver(array $payload, string $endpoint = 'beratung', ?string $secret = 'geheim', ?string $signature = null): TestResponse
    {
        $body = json_encode($payload);

        $headers = ['Content-Type' => 'application/json'];

        if ($signature !== null) {
            $headers['X-Cal-Signature-256'] = $signature;
        } elseif ($secret !== null) {
            $headers['X-Cal-Signature-256'] = hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/!/statamic-booking/'.$endpoint, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function created(array $overrides = []): array
    {
        return array_replace_recursive([
            'triggerEvent' => 'BOOKING_CREATED',
            'payload' => [
                'uid' => 'cal-1',
                'title' => 'Erstgespräch',
                'startTime' => '2026-09-01T10:00:00Z',
                'endTime' => '2026-09-01T10:30:00Z',
                'eventTypeId' => 7,
                'attendees' => [[
                    'name' => 'Maria Beispiel',
                    'email' => 'maria@example.com',
                    'timeZone' => 'Europe/Berlin',
                ]],
                'metadata' => ['videoCallUrl' => 'https://zoom.example/abc'],
            ],
        ], $overrides);
    }
}

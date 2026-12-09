<?php

namespace Goldnead\StatamicBooking\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property string $timezone
 * @property array<string, list<array{string, string}>> $weekly
 * @property string|null $feed_token
 */
class Schedule extends Model
{
    protected $guarded = [];

    protected $attributes = ['timezone' => 'Europe/Berlin'];

    /**
     * The hours of the site's default host: what every single-host code path meant before there were hosts.
     * With more than one host this is a bug at the call site (it would quietly compute for the wrong person),
     * so a test run throws instead; production keeps answering for the default host.
     */
    public static function current(): self
    {
        if (config('statamic-booking.strict_hosts', app()->runningUnitTests()) && Host::query()->count() > 1) {
            throw new LogicException('Schedule::current() asked for "the" schedule on a site with several hosts: use Schedule::forHost().');
        }

        return self::forHost(Host::default());
    }

    public static function forHost(Host $host): self
    {
        return static::query()->createOrFirst(['host_id' => $host->id], ['weekly' => []]);
    }

    /** Makes sure the row `lockCurrent()` locks exists. Call before the transaction. */
    public static function ensureLockRow(): void
    {
        self::forHost(Host::default());
    }

    /**
     * The one lock every booking, move, cancellation and setup change takes: the default host's schedule row.
     *
     * ponytail: global on purpose (draft wave 2, decision 4a). One booking at a time per site is fine for single-digit
     * bookings per minute and always correct. Upgrade path when it is measurably too slow: lock per host (a collective
     * booking locks all its hosts in ascending host id, a group booking the session row) and prove each variant
     * against MySQL in ConcurrentBookingTest.
     */
    public static function lockCurrent(): self
    {
        $query = self::query()->where('host_id', Host::default()->id);

        // SQLite ignores FOR UPDATE, so acquire its write lock explicitly.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $query->toBase()->update(['id' => DB::raw('id')]);
        }

        return $query->lockForUpdate()->firstOrFail();
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class, 'host_id');
    }

    public function getTable(): string
    {
        return Booking::tableName().'_schedule';
    }

    /** The stored token, or null when none is set or it no longer decrypts (APP_KEY changed): then a new one is issued. */
    public function feedTokenOrNull(): ?string
    {
        $raw = $this->getRawOriginal('feed_token');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Crypt::decryptString($raw);
        } catch (DecryptException $e) {
            report($e);

            return null;
        }
    }

    public function ensureFeedToken(): string
    {
        return $this->feedTokenOrNull() ?? DB::transaction(function (): string {
            $query = self::query()->whereKey($this->getKey());
            if (DB::connection()->getDriverName() === 'sqlite') {
                $query->toBase()->update(['id' => DB::raw('id')]);
            }
            $schedule = $query->lockForUpdate()->firstOrFail();

            return $schedule->feedTokenOrNull() ?? $schedule->regenerateFeedToken();
        });
    }

    public function regenerateFeedToken(): string
    {
        $token = Str::random(40);
        // Written around the cast: update() would decrypt the old value to compare, which fails for a broken one.
        $this->newQuery()->whereKey($this->getKey())->update(['feed_token' => Crypt::encryptString($token), 'updated_at' => now()]);
        $this->refresh();

        return $token;
    }

    protected function casts(): array
    {
        return ['weekly' => 'array', 'feed_token' => 'encrypted'];
    }
}

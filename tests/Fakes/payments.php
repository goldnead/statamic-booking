<?php

namespace Goldnead\StatamicBooking\Tests\Fakes;

use Closure;
use Illuminate\Database\Eloquent\Model;

class BookingCatalogue
{
    public static Closure $resolve;

    public static Closure $all;

    public static function extend(callable $resolver): void
    {
        self::$resolve = $resolver;
    }

    public static function contribute(callable $contributor): void
    {
        self::$all = $contributor;
    }
}

class BookingCheckout
{
    public ?\Throwable $failure = null;

    public bool $refuse = false;

    public array $arguments = [];

    public ?Closure $beforeResolve = null;

    public ?array $product = null;

    public function start(string $product, array $buyer, ?string $returnUrl, mixed $discount, array $details): ?object
    {
        $this->arguments = func_get_args();

        if ($this->beforeResolve !== null) {
            ($this->beforeResolve)();
        }
        // Nur wenn die Bridge den Resolver registriert hat (nicht jeder Test bootet sie).
        $this->product = isset(BookingCatalogue::$resolve) ? (BookingCatalogue::$resolve)($product) : null;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->refuse ? null : (object) ['checkoutUrl' => 'https://payments.example.com/checkout'];
    }

    public function refusal(): ?string
    {
        return $this->refuse ? 'Checkout refused for this buyer.' : null;
    }
}

class BookingPayment extends Model
{
    public const STATUS_PAID = 'paid';

    protected $table = 'payments';

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];
}

foreach ([
    BookingCatalogue::class => 'Goldnead\StatamicPayments\Support\Catalogue',
    BookingCheckout::class => 'Goldnead\StatamicPayments\Support\Checkout',
    BookingPayment::class => 'Goldnead\StatamicPayments\Models\Payment',
] as $fake => $class) {
    class_alias($fake, $class);
}

<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Models\PaymentAttempt;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

class ProviderRegistry
{
    private const MAP = [
        'mock' => MockProvider::class,
        'snippe' => SnippeProvider::class,
        'azampay' => AzampayProvider::class,
        'selcom' => SelcomProvider::class,
        'gofreshpay' => GoFreshPayProvider::class,
        'gofreshpay_card' => GoFreshPayCardProvider::class,
    ];

    public function __construct(private readonly Container $app) {}

    /** @return list<string> */
    public function enabled(): array
    {
        return array_values(array_filter(
            (array) config('nguzopay.payments.providers'),
            fn (string $code) => isset(self::MAP[$code]) && ! ($code === 'mock' && $this->app->isProduction()),
        ));
    }

    public function isEnabled(string $code): bool
    {
        return in_array($code, $this->enabled(), true);
    }

    /** The adapter acting for NguzoPay's own account. Only for providers NguzoPay has switched on. */
    public function get(string $code): CollectionProvider
    {
        if (! $this->isEnabled($code)) {
            throw new InvalidArgumentException("Payment provider [{$code}] is not enabled.");
        }

        return $this->app->make(self::MAP[$code]);
    }

    /**
     * The adapter acting for an account (D-043): a business's own keys work even when
     * NguzoPay has not switched the provider on for itself. Null connection = NguzoPay's.
     */
    public function for(string $code, ?ProviderConnection $connection): CollectionProvider
    {
        if ($connection?->isOwn()) {
            if (! $this->knows($code)) {
                throw new InvalidArgumentException("Payment provider [{$code}] is not known.");
            }

            return $this->app->make(self::MAP[$code])->forConnection($connection);
        }

        return $this->get($code);
    }

    /** The adapter for the account an attempt was sent with. */
    public function forAttempt(PaymentAttempt $attempt): CollectionProvider
    {
        return $this->for($attempt->provider, $attempt->provider_connection_id ? $attempt->connection : null);
    }

    /** The attempt's account can still be asked (own keys always; NguzoPay's only while switched on). */
    public function canServe(PaymentAttempt $attempt): bool
    {
        return $attempt->provider_connection_id ? $this->knows($attempt->provider) : $this->isEnabled($attempt->provider);
    }

    /** A real provider adapter exists (the test network never in production). */
    public function knows(string $code): bool
    {
        return isset(self::MAP[$code]) && ! ($code === 'mock' && $this->app->isProduction());
    }

    public function default(): string
    {
        $default = (string) config('nguzopay.payments.default_provider');

        return $this->isEnabled($default) ? $default : ($this->enabled()[0] ?? $default);
    }
}

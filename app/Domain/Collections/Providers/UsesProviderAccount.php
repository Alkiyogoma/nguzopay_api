<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Connections\ProviderConnection;

/**
 * Which account a provider adapter acts for (D-043): NguzoPay's own (the .env settings)
 * or a business's own account (its keys from provider_connections, laid over the
 * .env settings). The adapter is cloned per account, so nothing global changes.
 */
trait UsesProviderAccount
{
    private ?ProviderConnection $connection = null;

    /** A copy of this adapter that acts for the given account (null = NguzoPay's). */
    public function forConnection(?ProviderConnection $connection): static
    {
        if ($connection !== null && ! $connection->isOwn()) {
            $connection = null; // a "platform" row uses NguzoPay's account
        }

        $copy = clone $this;
        $copy->connection = $connection;

        return $copy;
    }

    public function connection(): ?ProviderConnection
    {
        return $this->connection;
    }

    /** Settings for the current account: .env values, overridden by the business's own keys. */
    protected function cfg(?string $key = null, mixed $default = null): mixed
    {
        $config = (array) config('nguzopay.payments.'.$this->accountConfigKey());
        if ($this->connection) {
            $config = array_replace_recursive($config, $this->connection->settings());
        }

        return $key === null ? $config : data_get($config, $key, $default);
    }

    /** Where this account's callbacks go: /webhooks/{provider} or /webhooks/{provider}/{token}. */
    protected function callbackUrl(string $provider): string
    {
        $base = rtrim((string) config('nguzopay.payments.webhook_base_url'), '/')."/api/v1/webhooks/{$provider}";

        return $this->connection ? $base.'/'.$this->connection->webhook_token : $base;
    }

    /** Cache keys (tokens, keys) must never be shared between accounts. */
    protected function accountCacheKey(string $key): string
    {
        return $this->connection ? "{$key}:conn:{$this->connection->id}" : $key;
    }

    /** "NguzoPay's" or "this business's" for error messages. */
    protected function accountOwner(): string
    {
        return $this->connection ? "the business's own" : "NguzoPay's";
    }

    protected function accountConfigKey(): string
    {
        return $this->code();
    }
}

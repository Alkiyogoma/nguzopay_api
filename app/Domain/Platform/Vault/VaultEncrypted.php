<?php

namespace App\Domain\Platform\Vault;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent cast: `'credentials' => VaultEncrypted::class.':json'` or `VaultEncrypted::class`.
 * The context binds the ciphertext to table + primary key + column.
 * The model must have its primary key before the attribute is set (assign the ULID first).
 */
class VaultEncrypted implements CastsAttributes
{
    public function __construct(private readonly string $format = 'string') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $plain = app(SecretVault::class)->decrypt($value, $this->context($model, $key));

        return $this->format === 'json' ? json_decode($plain, true, flags: JSON_THROW_ON_ERROR) : $plain;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        // The key cannot be generated here: Eloquent replaces the attributes with the
        // cast's result, which would drop an id set from inside the cast, so the
        // ciphertext would be bound to an id the row never gets. Set the id first.
        if ($model->getKey() === null) {
            throw new VaultException('Vault-encrypted attributes need the model key before they are set (e.g. $model->id = $model->newUniqueId()).');
        }

        $plain = $this->format === 'json' ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value;

        return app(SecretVault::class)->encrypt($plain, $this->context($model, $key));
    }

    private function context(Model $model, string $key): string
    {
        return $model->getTable().':'.$model->getKey().':'.$key;
    }
}

<?php

namespace App\Domain\Developers\Services;

use App\Domain\Business\Models\Business;
use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Models\WebhookEndpoint;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Secret keys are "np_sk_" + 40 random characters, returned once and stored only as a SHA-256 hash. */
class ApiKeyService
{
    public const PREFIX = 'np_sk_';

    public function __construct(private readonly AuditLogger $audit) {}

    public const SIGNING_PREFIX = 'np_sig_';

    /**
     * Create an API key with its webhook endpoint in one shot: the key, its secret, its signing
     * secret (both shown once), and the webhook signing secret (also shown once).
     *
     * @param  array{url: string, events: array<int, string>, description?: ?string}  $webhook
     * @return array{0: ApiKey, 1: string, 2: string, 3: WebhookEndpoint, 4: string}
     */
    public function create(
        Business $business,
        string $name,
        array $scopes,
        ?CarbonInterface $expiresAt,
        User $actor,
        bool $requireSignature = false,
        ?array $webhook = null,
    ): array {
        $secret = self::PREFIX.Str::random(40);
        $signing = self::SIGNING_PREFIX.Str::random(40);

        return DB::transaction(function () use ($business, $name, $scopes, $expiresAt, $actor, $requireSignature, $webhook, $secret, $signing) {
            $key = new ApiKey([
                'name' => $name,
                'prefix' => substr($secret, 0, 14),
                'token_hash' => ApiKey::hash($secret),
                'scopes' => array_values(array_unique($scopes)),
                'expires_at' => $expiresAt,
                'created_by' => $actor->id,
                'require_signature' => $requireSignature,
            ]);
            $key->id = $key->newUniqueId();
            $key->business_id = $business->id;
            $key->signing_secret = $signing;
            $key->save();

            $this->audit->record('api_key.created', $key, ['name' => $name, 'prefix' => $key->prefix, 'scopes' => $key->scopes, 'require_signature' => $requireSignature], actor: $actor, business: $business);

            [$endpoint, $whsec] = $webhook
                ? app(WebhookEndpointService::class)->create($key, $webhook, $actor)
                : [null, null];

            return [$key, $secret, $signing, $endpoint, $whsec];
        });
    }

    /** New signing secret (D-039); the old one stops working at once. */
    public function rollSigningSecret(ApiKey $key, User $actor): string
    {
        $signing = self::SIGNING_PREFIX.Str::random(40);
        $key->signing_secret = $signing;
        $key->save();
        $this->audit->record('api_key.signing_secret_rolled', $key, ['prefix' => $key->prefix], actor: $actor, business: $key->loadMissing('business')->business);

        return $signing;
    }

    public function requireSignature(ApiKey $key, bool $required, User $actor): ApiKey
    {
        if ($required && ! $key->signing_secret) {
            throw ValidationException::withMessages(['require_signature' => 'Create a signing secret for this key first.']);
        }
        $key->forceFill(['require_signature' => $required])->save();
        $this->audit->record('api_key.signature_requirement_changed', $key, ['prefix' => $key->prefix, 'required' => $required], actor: $actor, business: $key->loadMissing('business')->business);

        return $key;
    }

    public function revoke(ApiKey $key, User $actor): ApiKey
    {
        if (! $key->revoked_at) {
            $key->forceFill(['revoked_at' => now()])->save();
            $this->audit->record('api_key.revoked', $key, ['name' => $key->name, 'prefix' => $key->prefix], actor: $actor, business: $key->loadMissing('business')->business);
        }

        return $key;
    }

    public function revokeAll(Business $business, User $actor): int
    {
        $count = $business->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->audit->record('api_key.revoked_all', $business, ['count' => $count], actor: $actor);

        return $count;
    }

    /** The key for a secret, if it may be used now. */
    public function resolve(string $secret): ?ApiKey
    {
        if (! str_starts_with($secret, self::PREFIX)) {
            return null;
        }
        $key = ApiKey::where('token_hash', ApiKey::hash($secret))->with('business')->first();

        return $key && $key->isUsable() ? $key : null;
    }
}

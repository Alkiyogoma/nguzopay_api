<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\Models\Business;
use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Services\ApiKeyService;
use App\Domain\Developers\Webhooks\WebhookEvents;
use App\Domain\Identity\Services\StepUp;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiKeyResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** API keys (D-028). The secret is in the create response only. */
class ApiKeyController extends Controller
{
    public function __construct(private readonly ApiKeyService $keys) {}

    public function index(Business $business): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);

        return response()->json([
            'data' => ApiKeyResource::collection($business->apiKeys()->with('creator', 'webhookEndpoint')->orderByRaw('case when revoked_at is null then 0 else 1 end')->latest()->get()),
            'scopes' => collect(ApiKey::SCOPES)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'events' => collect(WebhookEvents::ALL)->map(fn ($label, $value) => compact('value', 'label'))->values(),
        ]);
    }

    public function store(Request $request, Business $business, StepUp $stepUp): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(array_keys(ApiKey::SCOPES))],
            'expires_in_days' => ['nullable', 'integer', Rule::in([30, 90, 180, 365])],
            'require_signature' => ['sometimes', 'boolean'],
            // Webhook: each API key has its own callback URL and subscribed events.
            'callback_url' => ['required', 'string', 'max:500', 'url:https,http'],
            'webhook_description' => ['nullable', 'string', 'max:120'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(['*', ...WebhookEvents::types()])],
        ]);
        $stepUp->confirm($request, $request->user(), 'api_keys.create');

        [$key, $secret, $signing, $endpoint, $whsec] = $this->keys->create(
            $business, $data['name'], $data['scopes'],
            ! empty($data['expires_in_days']) ? CarbonImmutable::now()->addDays($data['expires_in_days']) : null,
            $request->user(),
            (bool) ($data['require_signature'] ?? false),
            webhook: [
                'url' => $data['callback_url'],
                'events' => $data['events'],
                'description' => $data['webhook_description'] ?? null,
            ],
        );

        return response()->json([
            'data' => new ApiKeyResource($key->load('creator', 'webhookEndpoint')),
            'secret' => $secret,
            'signing_secret' => $signing,
            'webhook_secret' => $whsec,
        ], 201);
    }

    /** Turn the signature requirement on or off (D-039). Turning it off weakens the key, so both need step-up. */
    public function update(Request $request, Business $business, ApiKey $apiKey, StepUp $stepUp): ApiKeyResource
    {
        $this->authorize('manageApiKeys', $business);
        $data = $request->validate(['require_signature' => ['required', 'boolean']]);
        $stepUp->confirm($request, $request->user(), 'api_keys.update');

        return new ApiKeyResource($this->keys->requireSignature($apiKey, $data['require_signature'], $request->user())->load('creator'));
    }

    public function rollSigningSecret(Request $request, Business $business, ApiKey $apiKey, StepUp $stepUp): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        abort_if($apiKey->revoked_at !== null, 422, 'This key is revoked.');
        $stepUp->confirm($request, $request->user(), 'api_keys.signing_secret');

        $signing = $this->keys->rollSigningSecret($apiKey, $request->user());

        return response()->json(['data' => new ApiKeyResource($apiKey->refresh()->load('creator')), 'signing_secret' => $signing]);
    }

    public function destroy(Request $request, Business $business, ApiKey $apiKey): ApiKeyResource
    {
        $this->authorize('manageApiKeys', $business);

        return new ApiKeyResource($this->keys->revoke($apiKey, $request->user()));
    }

    public function revokeAll(Request $request, Business $business): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);

        return response()->json(['revoked' => $this->keys->revokeAll($business, $request->user())]);
    }
}

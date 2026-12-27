<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Collections\Services\WebhookIngestor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Provider callbacks. Public: authenticity comes from each provider's signature. */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, ProviderRegistry $providers, WebhookIngestor $ingestor, ?string $token = null): JsonResponse
    {
        abort_if(app()->isProduction() && $provider === 'mock', 404);
        // NguzoPay's own account, or a business's own account picked by the URL token (D-043).
        $connection = $token !== null
            ? ProviderConnection::where('provider', $provider)->where('mode', ProviderConnection::OWN)->where('webhook_token', $token)->first()
            : null;
        abort_unless($token === null ? $providers->isEnabled($provider) : ($connection && $providers->knows($provider)), 404);

        // Snippe may send payout events to the collections URL too (account-level webhook).
        if ($provider === 'snippe' && SnippePayoutWebhookController::isPayoutEvent($request)) {
            return app()->call([app(SnippePayoutWebhookController::class), '__invoke'], ['request' => $request, 'token' => $token]);
        }

        $result = $ingestor->ingest($provider, $request, $connection);

        return response()->json(['status' => $result['status']], $result['http']);
    }
}

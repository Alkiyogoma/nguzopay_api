<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Payer lands here after GoFreshPay's hosted card checkout (D-050). The query string
 * is informational only — the webhook is the source of truth — so this controller
 * forwards the browser to the portal's pay page for the attempt, which polls the
 * intent for a final status. Unknown or empty `attempt` falls back to the portal home.
 */
class GoFreshPayCardReturnController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $portal = rtrim((string) config('nguzopay.frontend_url'), '/');
        $attemptId = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $request->query('attempt', ''))) ?? '';
        $status = strtoupper((string) $request->query('status', ''));
        $cancelled = (bool) $request->query('cancelled');

        if ($attemptId === '') {
            return redirect()->away($portal);
        }

        return redirect()->away(
            $portal.'/pay/card/'.$attemptId.'?status='.urlencode($cancelled ? 'CANCELLED' : ($status ?: 'PENDING'))
        );
    }
}

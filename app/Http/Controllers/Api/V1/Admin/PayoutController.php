<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ActionFailed;
use App\Domain\Identity\Services\StepUp;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\PayoutService;
use App\Http\Controllers\Controller;
use App\Http\Resources\PayoutResource;
use Illuminate\Http\Request;

/** NGUZO finance pays withdrawals by hand or sends them through a payout rail (Azampay, Snippe), and records outcomes here. */
class PayoutController extends Controller
{
    public function __construct(private readonly PayoutService $payouts) {}

    public function show(Payout $payout): PayoutResource
    {
        return new PayoutResource($payout->load('business', 'requestedBy', 'processedBy'));
    }

    public function processing(Request $request, Payout $payout): PayoutResource
    {
        return new PayoutResource($this->payouts->markProcessing($payout, $request->user())->load('business', 'requestedBy', 'processedBy'));
    }

    public function complete(Request $request, Payout $payout, StepUp $stepUp): PayoutResource
    {
        $data = $request->validate(['external_reference' => ['required', 'string', 'max:100']]);
        $stepUp->confirm($request, $request->user(), 'admin.payouts.complete');

        return new PayoutResource($this->payouts->complete($payout, $data['external_reference'], $request->user())->load('business', 'requestedBy', 'processedBy'));
    }

    /** Azampay name lookup for the recipient's wallet. */
    public function nameCheck(Request $request, Payout $payout): PayoutResource
    {
        $payout = $this->payouts->checkName($payout, $request->user())->load('business', 'requestedBy', 'processedBy');
        if (! ($payout->name_check['ok'] ?? false)) {
            throw new ActionFailed($payout->name_check['message'] ?? 'No account found.', 'name_check_failed', new PayoutResource($payout));
        }

        return new PayoutResource($payout);
    }

    /** Send the payout through Azampay instead of by hand (D-033). */
    public function sendAzampay(Request $request, Payout $payout, StepUp $stepUp): PayoutResource
    {
        $stepUp->confirm($request, $request->user(), 'admin.payouts.send_azampay');

        return $this->sent($this->payouts->sendViaAzampay($payout, $request->user()));
    }

    /** Send the payout through a payout rail: Azampay (D-033) or Snippe (D-042). */
    public function sendRail(Request $request, Payout $payout, string $rail, StepUp $stepUp): PayoutResource
    {
        $stepUp->confirm($request, $request->user(), "admin.payouts.send_{$rail}");

        return $this->sent($this->payouts->sendViaRail($payout, $rail, $request->user()));
    }

    /** Ask the payout's rail now how it ended. */
    public function checkAzampay(Payout $payout): PayoutResource
    {
        $this->payouts->confirmFromRail($payout);

        return new PayoutResource($payout->refresh()->load('business', 'requestedBy', 'processedBy'));
    }

    public function fail(Request $request, Payout $payout): PayoutResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return new PayoutResource($this->payouts->fail($payout, $data['reason'], $request->user())->load('business', 'requestedBy', 'processedBy'));
    }

    /**
     * After a rail send: a refusal puts the payout back to "requested" (or "failed" for a
     * business's own direct payout). That is a 422 with the payout in "data", not a 200.
     */
    private function sent(Payout $payout): PayoutResource
    {
        $payout->load('business', 'requestedBy', 'processedBy');
        if (in_array($payout->status, ['requested', 'failed'], true)) {
            throw new ActionFailed('The payout rail refused it: '.($payout->rail_message ?: $payout->failure_reason ?: 'no reason given').'.', 'payout_refused', new PayoutResource($payout));
        }

        return new PayoutResource($payout);
    }
}

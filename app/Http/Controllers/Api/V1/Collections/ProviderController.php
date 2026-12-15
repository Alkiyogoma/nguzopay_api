<?php

namespace App\Http\Controllers\Api\V1\Collections;

use App\Exceptions\ActionFailed;
use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Connections\ProviderCatalog;
use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Services\FeeCalculator;
use App\Domain\Identity\Services\StepUp;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Business → Payment providers (D-043): which providers the business uses and with whose account.
 * Own keys move where the money goes, so saving them needs the password (step-up).
 */
class ProviderController extends Controller
{
    public function __construct(private readonly ProviderAccounts $accounts) {}

    public function index(Business $business, FeeCalculator $fees): JsonResponse
    {
        $this->authorize('view', $business);

        // Example prices on TZS 100,000 so the choice is concrete.
        $example = 100_000;
        $rows = array_map(fn ($row) => $row + [
            'price' => ! $row['nguzopay_available'] ? null : $fees->quote($business, $example, $row['code'], $row['kind'] === 'bank' ? 'bank' : 'mobile_money')['fee'],
            'own_price' => $row['own_available'] ? $fees->quote($business, $example, $row['code'], 'mobile_money', RateCard::OWN)['fee'] : null,
            'payout_fee' => config("nguzopay.payouts.provider_fees.{$row['code']}"),
        ], $this->accounts->overview($business));

        return response()->json([
            'data' => $rows,
            'example_amount' => $example,
            'own_payout_fee' => (int) config('nguzopay.payouts.own_fee_fixed'),
            // What a payment request can be sent with, and the one used when none is chosen.
            'mobile_money' => $this->accounts->mobileMoney($business),
            'default_mobile_money' => $this->accounts->defaultFor($business),
            'can_edit' => request()->user()->can('update', $business),
        ]);
    }

    public function update(Request $request, Business $business, string $provider, StepUp $stepUp): JsonResponse
    {
        $this->authorize('update', $business);
        abort_unless(ProviderCatalog::get($provider), 404);

        $data = $request->validate([
            'mode' => ['required', Rule::in(['off', ProviderConnection::PLATFORM, ProviderConnection::OWN])],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4000'],
            'payouts_enabled' => ['nullable', 'boolean'],
        ]);
        if ($data['mode'] === ProviderConnection::OWN) {
            $stepUp->confirm($request, $request->user(), 'providers.own_keys');
        }
        $data['credentials'] = array_intersect_key((array) ($data['credentials'] ?? []), array_flip(ProviderCatalog::fieldKeys($provider)));

        $row = $this->accounts->save($business, $provider, $data, $request->user());
        $view = collect($this->accounts->overview($business))->firstWhere('code', $provider);
        $this->failIfKeysRejected($row, $view, 'Saved, but the keys did not work');

        return response()->json(['data' => $view, 'test' => $row->isOwn() ? ['ok' => true, 'message' => $row->test_message] : null]);
    }

    /** Test the saved own keys again (e.g. after fixing them at the provider). */
    public function test(Business $business, string $provider): JsonResponse
    {
        $this->authorize('update', $business);
        $row = ProviderConnection::where('business_id', $business->id)->where('provider', $provider)->where('mode', ProviderConnection::OWN)->firstOrFail();

        $this->accounts->test($row);
        $row->save();

        $view = collect($this->accounts->overview($business))->firstWhere('code', $provider);
        $this->failIfKeysRejected($row, $view, 'The keys did not work');

        return response()->json(['data' => $view, 'test' => ['ok' => true, 'message' => $row->test_message]]);
    }

    /** Own keys that fail the provider's test are a 422, never a 200 with ok=false. */
    private function failIfKeysRejected(ProviderConnection $row, ?array $view, string $lead): void
    {
        if ($row->isOwn() && $row->status !== 'active') {
            $reason = $row->test_message ?: 'The provider did not accept them.';
            throw new ActionFailed("{$lead}: {$reason}", 'provider_keys_rejected', [
                'data' => $view,
                'test' => ['ok' => false, 'message' => $row->test_message],
            ]);
        }
    }

    /** NguzoPay's monthly fee statements for own-account payments and payouts. */
    public function statements(Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);

        return response()->json(['data' => FeeStatement::where('business_id', $business->id)->latest('period_start')->limit(24)->get()->map->toPortal()]);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Services\FeeCalculator;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Rate cards (D-041). Admins set platform prices per channel and provider, and
 * per-business overrides; merchants see what applies to them.
 */
class PricingController extends Controller
{
    /** Which channel each provider collects on, for the merchant's price list. */
    private const PROVIDER_CHANNEL = [
        'snippe' => 'mobile_money', 'azampay' => 'mobile_money', 'selcom' => 'mobile_money',
        'crdb' => 'bank', 'nmb' => 'bank', 'azampay_billpay' => 'bank',
    ];

    public function __construct(private readonly FeeCalculator $fees, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['business_id' => ['nullable', 'string'], 'scope' => ['nullable', Rule::in(['platform', 'business', 'all'])]]);
        $scope = $f['scope'] ?? 'all';

        $cards = RateCard::with('business:id,legal_name,trading_name,code')
            ->when($f['business_id'] ?? null, fn ($q, $id) => $q->where('business_id', $id))
            ->when($scope === 'platform', fn ($q) => $q->whereNull('business_id'))
            ->when($scope === 'business', fn ($q) => $q->whereNotNull('business_id'))
            ->orderByRaw('business_id is not null')->orderBy('channel')->orderBy('provider')->get();

        return response()->json([
            'data' => $cards->map(fn (RateCard $c) => $this->card($c)),
            'channels' => collect(RateCard::CHANNELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'providers' => collect(RateCard::PROVIDERS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'accounts' => collect(RateCard::ACCOUNTS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'own_default' => ['fee_bps' => (int) config('nguzopay.pricing.own_fee_bps'), 'fee_fixed' => (int) config('nguzopay.pricing.own_fee_fixed')],
            'default' => ['fee_bps' => (int) config('nguzopay.pricing.fee_bps'), 'fee_fixed' => (int) config('nguzopay.pricing.fee_fixed')],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->ensureUnique($data);

        $card = RateCard::create(collect($data)->except('reason')->all() + ['account' => RateCard::PLATFORM, 'updated_by' => $request->user()->id]);
        $this->audit->record('rate_card.created', $card, ['card' => $this->card($card), 'reason' => $data['reason']], actor: $request->user(), business: $card->business);

        return response()->json(['data' => $this->card($card->load('business'))], 201);
    }

    public function update(Request $request, RateCard $rateCard): JsonResponse
    {
        $data = $this->validated($request, $rateCard);
        $this->ensureUnique($data, $rateCard);

        $before = $this->card($rateCard);
        $rateCard->fill(collect($data)->except('reason')->all() + ['updated_by' => $request->user()->id])->save();
        $this->audit->record('rate_card.updated', $rateCard, ['before' => $before, 'after' => $this->card($rateCard), 'reason' => $data['reason']], actor: $request->user(), business: $rateCard->business);

        return response()->json(['data' => $this->card($rateCard->load('business'))]);
    }

    public function destroy(Request $request, RateCard $rateCard): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->audit->record('rate_card.deleted', $rateCard, ['card' => $this->card($rateCard), 'reason' => $data['reason']], actor: $request->user(), business: $rateCard->business);
        $rateCard->delete();

        return response()->json(null, 204);
    }

    /** What NguzoPay would charge on an amount, and which rule decided it. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['nullable', 'string', 'exists:businesses,id'],
            'channel' => ['nullable', Rule::in(array_keys(RateCard::CHANNELS))],
            'provider' => ['nullable', Rule::in(array_keys(RateCard::PROVIDERS))],
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'account' => ['nullable', Rule::in(array_keys(RateCard::ACCOUNTS))],
        ]);
        $business = isset($data['business_id']) ? Business::find($data['business_id']) : null;
        $q = $this->fees->quote($business, $data['amount'], $data['provider'] ?? null, $data['channel'] ?? null, $data['account'] ?? RateCard::PLATFORM);

        return response()->json(['data' => ['fee' => $q['fee'], 'source' => $q['source'], 'card' => $q['card'] ? $this->card($q['card']) : null]]);
    }

    /** The merchant's own price list: one row per way of paying. */
    public function business(Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);
        $example = 100_000;

        $rows = collect(self::PROVIDER_CHANNEL)->map(function (string $channel, string $provider) use ($business, $example) {
            $q = $this->fees->quote($business, $example, $provider, $channel);
            $card = $q['card'];
            [$bps, $fixed] = match ($q['source']) {
                'business_override' => [$business->fee_bps ?? (int) config('nguzopay.pricing.fee_bps'), $business->fee_fixed ?? (int) config('nguzopay.pricing.fee_fixed')],
                'default' => [(int) config('nguzopay.pricing.fee_bps'), (int) config('nguzopay.pricing.fee_fixed')],
                default => [$card->fee_bps, $card->fee_fixed],
            };

            return [
                'provider' => $provider,
                'provider_label' => RateCard::PROVIDERS[$provider],
                'channel' => $channel,
                'fee_bps' => (int) $bps,
                'fee_fixed' => (int) $fixed,
                'min_fee' => $card?->min_fee,
                'max_fee' => $card?->max_fee,
                'example_amount' => $example,
                'example_fee' => $q['fee'],
                'special' => in_array($q['source'], ['business_card', 'business_override'], true),
            ];
        })->values();

        return response()->json(['data' => $rows, 'note' => 'NguzoPay fees only. Network (provider) fees are shown on each payment.']);
    }

    private function validated(Request $request, ?RateCard $card = null): array
    {
        $req = $card ? 'sometimes' : 'nullable';
        $data = $request->validate([
            'business_id' => [$card ? 'prohibited' : 'nullable', 'string', 'exists:businesses,id'],
            'channel' => [$req, 'nullable', Rule::in(array_keys(RateCard::CHANNELS))],
            'provider' => [$req, 'nullable', Rule::in(array_keys(RateCard::PROVIDERS))],
            'account' => [$card ? 'prohibited' : 'nullable', Rule::in(array_keys(RateCard::ACCOUNTS))],
            'fee_bps' => [$card ? 'sometimes' : 'required', 'integer', 'min:0', 'max:1000'],
            'fee_fixed' => [$card ? 'sometimes' : 'required', 'integer', 'min:0', 'max:100000'],
            'min_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'max_fee' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'note' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $min = array_key_exists('min_fee', $data) ? $data['min_fee'] : $card?->min_fee;
        $max = array_key_exists('max_fee', $data) ? $data['max_fee'] : $card?->max_fee;
        if ($min !== null && $max !== null && $max < $min) {
            throw ValidationException::withMessages(['max_fee' => 'The maximum fee cannot be below the minimum.']);
        }

        return $data;
    }

    private function ensureUnique(array $data, ?RateCard $card = null): void
    {
        $businessId = $card ? $card->business_id : ($data['business_id'] ?? null);
        $channel = array_key_exists('channel', $data) ? $data['channel'] : $card?->channel;
        $provider = array_key_exists('provider', $data) ? $data['provider'] : $card?->provider;

        $account = $card ? $card->account : ($data['account'] ?? RateCard::PLATFORM);
        $exists = RateCard::query()
            ->where('account', $account)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId), fn ($q) => $q->whereNull('business_id'))
            ->when($channel, fn ($q) => $q->where('channel', $channel), fn ($q) => $q->whereNull('channel'))
            ->when($provider, fn ($q) => $q->where('provider', $provider), fn ($q) => $q->whereNull('provider'))
            ->when($card, fn ($q) => $q->whereKeyNot($card->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['provider' => 'A rate card for this channel and provider already exists. Edit it instead.']);
        }
    }

    private function card(RateCard $c): array
    {
        $c->loadMissing('business');

        return [
            'id' => $c->id,
            'business' => $c->business_id ? ['id' => $c->business_id, 'name' => $c->business?->displayName(), 'merchant_code' => $c->business?->code] : null,
            'channel' => $c->channel,
            'provider' => $c->provider,
            'account' => $c->account ?? RateCard::PLATFORM,
            'fee_bps' => $c->fee_bps,
            'fee_fixed' => $c->fee_fixed,
            'min_fee' => $c->min_fee,
            'max_fee' => $c->max_fee,
            'note' => $c->note,
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }
}

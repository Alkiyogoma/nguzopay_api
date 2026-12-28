<?php

namespace App\Domain\Collections\Services;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\ProviderRoutingRule;

/**
 * Pick the underlying provider for an incoming request. Rules are admin-managed
 * (business-scoped first, then platform-wide), sorted by priority (higher first),
 * the first match that names a provider the business can actually use wins. No
 * match → the business's own default (ProviderAccounts::defaultFor).
 */
class PaymentRouter
{
    public function __construct(private readonly ProviderAccounts $accounts) {}

    public function pick(Business $business, ?string $channel, ?MobileOperator $operator, int $amount): ?string
    {
        $rules = ProviderRoutingRule::query()
            ->where('enabled', true)
            ->where(fn ($q) => $q->whereNull('business_id')->orWhere('business_id', $business->id))
            // business-scoped first (orderByRaw keeps rows with business_id non-null above nulls)
            ->orderByRaw('CASE WHEN business_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        $available = $this->accounts->mobileMoney($business);

        foreach ($rules as $rule) {
            if (! $rule->matches($channel, $operator, $amount)) {
                continue;
            }
            if (! in_array($rule->provider, $available, true)) {
                continue; // the rule names a provider that isn't switched on here
            }

            return $rule->provider;
        }

        return $this->accounts->defaultFor($business);
    }
}

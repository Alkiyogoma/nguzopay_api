<?php

namespace App\Domain\Collections\Reports;

use App\Domain\Business\Models\Business;
use App\Domain\Payouts\Models\Beneficiary;
use App\Domain\Payouts\Models\BeneficiaryGroup;
use App\Domain\Payouts\Models\Payout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A business's saved recipients (P3-1, D-050), with what each has been paid. */
class BeneficiariesReport extends Report
{
    private const STATE = ['active' => 'Active', 'archived' => 'Archived'];

    public function title(): string
    {
        return 'Beneficiaries';
    }

    protected function base(?Business $business): Builder
    {
        $paid = fn ($q) => $q->where('payouts.status', 'completed');

        return Beneficiary::where('beneficiaries.business_id', $business->id)
            ->with('group:id,name')
            ->withSum(['payouts as paid_total' => $paid], 'amount')
            ->withCount(['payouts as paid_count' => $paid])
            ->withMax(['payouts as last_paid_at' => $paid], 'created_at')
            ->orderBy('beneficiaries.name');
    }

    protected function dateColumn(): string
    {
        return 'beneficiaries.created_at';
    }

    protected function rules(): array
    {
        return [
            'state' => ['nullable', Rule::in(array_keys(self::STATE))],
            'channel' => ['nullable', Rule::in(['mobile_money', 'bank'])],
            'name_check' => ['nullable', Rule::in([...array_keys(Beneficiary::CHECKS), 'attention'])],
            'group_id' => ['nullable', 'string', 'max:30'],
        ];
    }

    protected function filter(Builder $query, array $f): void
    {
        match ($f['state'] ?? 'active') {
            'archived' => $query->whereNotNull('beneficiaries.archived_at'),
            default => $query->whereNull('beneficiaries.archived_at'),
        };
        if (! empty($f['channel'])) {
            $query->where('beneficiaries.channel', $f['channel']);
        }
        if (! empty($f['name_check'])) {
            $f['name_check'] === 'attention'
                ? $query->whereIn('beneficiaries.name_check', ['mismatch', 'not_found'])
                : $query->where('beneficiaries.name_check', $f['name_check']);
        }
        if (! empty($f['group_id'])) {
            $f['group_id'] === 'none' ? $query->whereNull('beneficiaries.group_id') : $query->where('beneficiaries.group_id', $f['group_id']);
        }
        if (! empty($f['q'])) {
            $like = self::like($f['q']);
            $digits = preg_replace('/\D/', '', $f['q']);
            $query->where(fn ($w) => $w->where('beneficiaries.name', 'like', $like)->orWhere('beneficiaries.reference', 'like', $like)
                ->orWhere('beneficiaries.registered_name', 'like', $like)
                ->orWhere('beneficiaries.account_number', 'like', self::like(strlen($digits) >= 4 ? ltrim($digits, '0') : $f['q'])));
        }
    }

    protected function describe(array $f): array
    {
        return array_values(array_filter([
            'Showing: '.self::STATE[$f['state'] ?? 'active'],
            ! empty($f['channel']) ? 'Channel: '.($f['channel'] === 'bank' ? 'Bank' : 'Mobile money') : null,
            ! empty($f['name_check']) ? 'Name check: '.($f['name_check'] === 'attention' ? 'Needs attention' : Beneficiary::CHECKS[$f['name_check']]) : null,
            ! empty($f['group_id']) ? 'Group: '.($f['group_id'] === 'none' ? 'No group' : (BeneficiaryGroup::find($f['group_id'])?->name ?? '—')) : null,
        ]));
    }

    public function summary(Builder $filtered, ?Business $business): array
    {
        $q = fn () => (clone $filtered)->reorder()->setEagerLoads([]);
        $ids = fn () => $q()->select('beneficiaries.id');

        return [
            self::card('saved', 'Saved', $q()->count()),
            self::card('matched', 'Name confirmed', $q()->where('beneficiaries.name_check', 'matched')->count()),
            self::card('attention', 'Check needed', $q()->whereIn('beneficiaries.name_check', ['mismatch', 'not_found'])->count()),
            self::card('paid', 'Paid', (int) Payout::whereIn('beneficiary_id', $ids())->where('status', 'completed')->sum('amount'), 'money'),
        ];
    }

    public function columns(): array
    {
        return [
            'name' => ['Name', 'text'],
            'reference' => ['Reference', 'text'],
            'via' => ['Network / bank', 'text'],
            'account' => ['Account', 'text'],
            'group' => ['Group', 'text'],
            'check' => ['Name check', 'text'],
            'registered' => ['Registered name', 'text'],
            'amount' => ['Usual amount', 'money'],
            'paid' => ['Paid', 'money'],
            'last_paid' => ['Last paid', 'datetime'],
        ];
    }

    /** @param  Beneficiary  $b */
    public function row(Model $b): array
    {
        return [
            'name' => $b->name,
            'reference' => $b->reference,
            'via' => $b->via(),
            'account' => $b->account_number,
            'group' => $b->group?->name,
            'check' => Beneficiary::CHECKS[$b->name_check] ?? $b->name_check,
            'registered' => $b->registered_name,
            'amount' => $b->default_amount,
            'paid' => (int) $b->paid_total,
            'last_paid' => $b->last_paid_at,
        ];
    }
}

<?php

namespace App\Domain\Collections\Reports\Admin;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\SuspenseItem;
use App\Domain\Collections\Reports\Report;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** The exception desk (P2-1, D-049): suspense items, with the same Print/Export as every list. */
class SuspenseReport extends Report
{
    use AcrossBusinesses;

    public const STAGES = ['open' => ['open'], 'awaiting' => ['pending_approval', 'refund_approved'], 'resolved' => ['resolved']];

    public const RESOLUTIONS = ['assigned' => 'Assigned to a business', 'refunded' => 'Refunded', 'written_off' => 'Written off', 'dismissed' => 'Dismissed'];

    public function title(): string
    {
        return 'Exceptions (suspense)';
    }

    protected function base(?Business $business): Builder
    {
        return SuspenseItem::query()->with(['business', 'payment', 'proposer', 'approver', 'resolver'])->latest('received_at');
    }

    protected function dateColumn(): string
    {
        return 'suspense_items.received_at';
    }

    protected function rules(): array
    {
        return [
            ...$this->businessRules(),
            'stage' => ['nullable', Rule::in(array_keys(self::STAGES))],
            'kind' => ['nullable', Rule::in(array_keys(SuspenseItem::KINDS))],
            'provider' => ['nullable', 'string', 'max:20'],
            'resolution' => ['nullable', Rule::in(array_keys(self::RESOLUTIONS))],
            'money' => ['nullable', Rule::in(['held', 'not_held'])],
            'older_than' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }

    protected function filter(Builder $query, array $f): void
    {
        $this->filterBusinesses($query, $f, 'business_id');
        if (! empty($f['stage'])) {
            $query->whereIn('status', self::STAGES[$f['stage']]);
        }
        foreach (['kind', 'provider', 'resolution'] as $col) {
            if (! empty($f[$col])) {
                $query->where($col, $f[$col]);
            }
        }
        if (! empty($f['money'])) {
            $query->where('holds_money', $f['money'] === 'held');
        }
        if (! empty($f['older_than'])) {
            $query->where('received_at', '<', now()->subDays((int) $f['older_than']));
        }
        if (! empty($f['q'])) {
            $like = self::like($f['q']);
            $query->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('provider_reference', 'like', $like)
                ->orWhere('payer_phone', 'like', $like)->orWhere('payer_name', 'like', $like)->orWhere('summary', 'like', $like));
        }
    }

    protected function describe(array $f): array
    {
        return array_values(array_filter([
            ...$this->describeBusinesses($f),
            ! empty($f['stage']) ? 'Stage: '.['open' => 'Open', 'awaiting' => 'Awaiting approval', 'resolved' => 'Resolved'][$f['stage']] : null,
            ! empty($f['kind']) ? 'Type: '.SuspenseItem::KINDS[$f['kind']] : null,
            ! empty($f['provider']) ? 'Provider: '.ucfirst($f['provider']) : null,
            ! empty($f['resolution']) ? 'Outcome: '.self::RESOLUTIONS[$f['resolution']] : null,
            ! empty($f['money']) ? ($f['money'] === 'held' ? 'Money held by NguzoPay' : 'No money held') : null,
            ! empty($f['older_than']) ? "Older than {$f['older_than']} days" : null,
        ]));
    }

    public function summary(Builder $filtered, ?Business $business): array
    {
        $q = fn () => (clone $filtered)->reorder()->setEagerLoads([]);
        $unresolved = fn () => $q()->where('status', '!=', 'resolved');
        $days = (int) config('nguzopay.suspense.alert_days', 2);

        return [
            self::card('open', 'Not resolved', $unresolved()->count()),
            self::card('held', 'Money held in suspense', (int) $unresolved()->where('holds_money', true)->sum('amount'), 'money'),
            self::card('old', "Older than {$days} days", $unresolved()->where('received_at', '<', now()->subDays($days))->count()),
            self::card('awaiting', 'Awaiting approval', $q()->whereIn('status', self::STAGES['awaiting'])->count()),
        ];
    }

    public function columns(): array
    {
        return [
            'reference' => ['Reference', 'text'],
            'received' => ['Received', 'datetime'],
            'kind' => ['Type', 'text'],
            'provider' => ['Provider', 'text'],
            'provider_reference' => ['Provider reference', 'text'],
            'payer' => ['Payer', 'text'],
            'amount' => ['Amount', 'money'],
            'held' => ['Held by NguzoPay', 'text'],
            'business' => ['Business', 'text'],
            'status' => ['Status', 'text'],
            'outcome' => ['Outcome', 'text'],
            'resolved' => ['Resolved', 'datetime'],
            'note' => ['Note', 'text'],
        ];
    }

    /** @param  SuspenseItem  $s */
    public function row(Model $s): array
    {
        return [
            'reference' => $s->reference,
            'received' => $s->received_at,
            'kind' => SuspenseItem::KINDS[$s->kind] ?? $s->kind,
            'provider' => ucfirst($s->provider),
            'provider_reference' => $s->provider_reference,
            'payer' => trim(($s->payer_name ?? '').' '.($s->payer_phone ?? '')) ?: null,
            'amount' => $s->amount,
            'held' => $s->holds_money ? 'Yes' : 'No',
            'business' => self::businessName($s->business),
            'status' => ['open' => 'Open', 'pending_approval' => 'Awaiting approval', 'refund_approved' => 'Refund to send', 'resolved' => 'Resolved'][$s->status] ?? $s->status,
            'outcome' => $s->resolution ? self::RESOLUTIONS[$s->resolution] : null,
            'resolved' => $s->resolved_at,
            'note' => $s->resolution_note,
        ];
    }
}

<?php

namespace App\Domain\Payouts\Services;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Identity\Models\User;
use App\Domain\Payouts\Models\Beneficiary;
use App\Domain\Payouts\Models\BeneficiaryGroup;
use App\Domain\Payouts\Support\TanzanianBanks;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saved recipients (P3-1, D-050). The account is normalised the same way a payout
 * normalises it, so a beneficiary always pays where it says; one entry per account.
 */
class BeneficiaryService
{
    public const IMPORT_MAX = 2000;

    public function __construct(
        private readonly PayoutService $payouts,
        private readonly NameLookup $lookup,
        private readonly AuditLogger $audit,
    ) {}

    public function create(Business $business, array $data, User $actor): Beneficiary
    {
        $fields = $this->fields($business, $data);
        $this->assertUnique($business, $fields['destination']);

        $b = $business->beneficiaries()->create($fields + ['created_by' => $actor->id, 'updated_by' => $actor->id]);
        $this->audit->record('beneficiary.created', $b, ['name' => $b->name, 'account' => $b->maskedAccount(), 'via' => $b->via()], actor: $actor, business: $business);

        return $this->checkName($b, $actor, audit: false);
    }

    /** Changing where the money goes clears the old name check and checks again. */
    public function update(Beneficiary $b, array $data, User $actor): Beneficiary
    {
        $fields = $this->fields($b->loadMissing('business')->business, $data + $this->current($b));
        $moved = $fields['destination'] !== $b->destination;
        if ($moved) {
            $this->assertUnique($b->business, $fields['destination'], $b->id);
        }
        $renamed = $fields['name'] !== $b->name;

        $b->fill($fields + ['updated_by' => $actor->id]);
        if ($moved || $renamed) {
            $b->fill(['name_check' => 'unchecked', 'registered_name' => null, 'name_check_message' => null, 'name_checked_at' => null]);
        }
        $changes = array_keys($b->getDirty());
        $b->save();

        $this->audit->record($moved ? 'beneficiary.account_changed' : 'beneficiary.updated', $b, [
            'name' => $b->name, 'account' => $b->maskedAccount(), 'via' => $b->via(), 'changed' => $changes,
        ], actor: $actor, business: $b->loadMissing('business')->business);

        return $moved || $renamed ? $this->checkName($b, $actor, audit: false) : $b;
    }

    public function checkName(Beneficiary $b, ?User $actor, bool $audit = true): Beneficiary
    {
        $result = $this->lookup->check($b->channel, $b->operator, $b->bank_code, $b->account_number, $b->name);
        $b->forceFill([
            'name_check' => $result['status'],
            'registered_name' => $result['name'] ? mb_substr($result['name'], 0, 150) : null,
            'name_check_message' => $result['message'] ? mb_substr($result['message'], 0, 255) : null,
            'name_checked_at' => now(),
        ])->save();

        if ($audit) {
            $this->audit->record('beneficiary.name_checked', $b, ['name' => $b->name, 'result' => $result['status'], 'found' => $result['name']], actor: $actor, business: $b->loadMissing('business')->business);
        }

        return $b;
    }

    public function archive(Beneficiary $b, User $actor): Beneficiary
    {
        $b->forceFill(['archived_at' => now(), 'updated_by' => $actor->id])->save();
        $this->audit->record('beneficiary.archived', $b, ['name' => $b->name], actor: $actor, business: $b->loadMissing('business')->business);

        return $b;
    }

    public function restore(Beneficiary $b, User $actor): Beneficiary
    {
        $b->forceFill(['archived_at' => null, 'updated_by' => $actor->id])->save();
        $this->audit->record('beneficiary.restored', $b, ['name' => $b->name], actor: $actor, business: $b->loadMissing('business')->business);

        return $b;
    }

    /**
     * CSV rows → preview (dry run) or saved beneficiaries. Each row: name, account, network or bank,
     * and optionally reference, group, phone, amount. Duplicates (already saved, or twice in the file)
     * are skipped, never overwritten. New groups are created by name.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array>, counts: array{new: int, duplicate: int, error: int}, created: int}
     */
    public function import(Business $business, array $rows, User $actor, bool $dryRun): array
    {
        if (count($rows) > self::IMPORT_MAX) {
            throw ValidationException::withMessages(['rows' => 'Import up to '.number_format(self::IMPORT_MAX).' rows at a time.']);
        }

        $existing = $business->beneficiaries()->pluck('destination')->flip();
        $groups = $business->beneficiaryGroups()->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id]);
        $seen = [];
        $preview = [];

        foreach (array_values($rows) as $i => $row) {
            $row = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row);
            $line = ['line' => $i + 1, 'name' => (string) ($row['name'] ?? ''), 'account' => (string) ($row['account'] ?? ''), 'group' => ($row['group'] ?? '') ?: null];
            try {
                $fields = $this->fields($business, $this->fromCsv($row));
            } catch (ValidationException $e) {
                $preview[] = $line + ['status' => 'error', 'message' => collect($e->errors())->flatten()->first()];

                continue;
            }
            $line['via'] = $fields['channel'] === 'bank' ? (TanzanianBanks::ALL[$fields['bank_code']] ?? 'Bank') : $fields['operator']->label();
            if (isset($existing[$fields['destination']]) || isset($seen[$fields['destination']])) {
                $preview[] = $line + ['status' => 'duplicate', 'message' => isset($seen[$fields['destination']]) ? 'Repeated in this file.' : 'Already saved.'];

                continue;
            }
            $seen[$fields['destination']] = true;
            $preview[] = $line + ['status' => 'new', 'message' => null, 'fields' => $fields];
        }

        $created = 0;
        if (! $dryRun) {
            DB::transaction(function () use ($business, $actor, &$preview, &$created, $groups) {
                foreach ($preview as &$line) {
                    if ($line['status'] !== 'new') {
                        continue;
                    }
                    $groupId = null;
                    if ($line['group']) {
                        $key = mb_strtolower(mb_substr($line['group'], 0, 80));
                        $groupId = $groups[$key] ??= $business->beneficiaryGroups()->create(['name' => mb_substr($line['group'], 0, 80)])->id;
                    }
                    $b = $business->beneficiaries()->create(['group_id' => $groupId, 'created_by' => $actor->id, 'updated_by' => $actor->id] + $line['fields']);
                    $line['id'] = $b->id;
                    $created++;
                }
            });
            $this->audit->record('beneficiaries.imported', $business, ['created' => $created, 'rows' => count($preview)], actor: $actor);
        }

        $counts = ['new' => 0, 'duplicate' => 0, 'error' => 0];
        foreach ($preview as &$line) {
            $counts[$line['status']]++;
            unset($line['fields']);
        }

        return ['rows' => $preview, 'counts' => $counts, 'created' => $created];
    }

    public function moveToGroup(Business $business, array $ids, ?string $groupId, User $actor): int
    {
        $moved = $business->beneficiaries()->whereIn('id', $ids)->update(['group_id' => $groupId, 'updated_by' => $actor->id]);
        $this->audit->record('beneficiaries.moved_to_group', $business, ['group_id' => $groupId, 'beneficiaries' => $moved], actor: $actor);

        return $moved;
    }

    public function deleteGroup(BeneficiaryGroup $group, User $actor): int
    {
        $moved = $group->beneficiaries()->update(['group_id' => null]);
        $group->delete();
        $this->audit->record('beneficiary_group.deleted', $group, ['name' => $group->name, 'beneficiaries' => $moved], actor: $actor, business: $group->loadMissing('business')->business);

        return $moved;
    }

    /** Validated, normalised columns for a beneficiary. */
    private function fields(Business $business, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw ValidationException::withMessages(['name' => 'Enter the recipient\'s name.']);
        }

        $destination = $this->payouts->destination([
            'channel' => $data['channel'] ?? null,
            'operator' => $data['operator'] ?? null,
            'bank_name' => $data['bank_name'] ?? null,
            'recipient_account' => $data['account_number'] ?? '',
            'recipient_name' => $name,
        ]);
        $bank = $destination['channel'] === 'bank' ? TanzanianBanks::codeFor($destination['bank_name']) : null;

        $groupId = $data['group_id'] ?? null;
        if ($groupId && ! $business->beneficiaryGroups()->whereKey($groupId)->exists()) {
            throw ValidationException::withMessages(['group_id' => 'Choose one of your groups.']);
        }
        $amount = $data['default_amount'] ?? null;
        if ($amount !== null && $amount !== '' && (! is_numeric($amount) || (int) $amount < 1)) {
            throw ValidationException::withMessages(['default_amount' => 'Enter an amount in TZS.']);
        }

        return [
            'name' => $name,
            'reference' => ($data['reference'] ?? null) ? mb_substr(trim((string) $data['reference']), 0, 40) : null,
            'channel' => $destination['channel'],
            'operator' => $destination['operator'],
            'bank_code' => $bank,
            'account_number' => $destination['recipient_account'],
            'destination' => $destination['channel'] === 'bank' ? "bank:{$bank}:{$destination['recipient_account']}" : "mm:{$destination['recipient_account']}",
            'group_id' => $groupId ?: null,
            'phone' => ($data['phone'] ?? null) ? mb_substr(trim((string) $data['phone']), 0, 20) : null,
            'default_amount' => $amount !== null && $amount !== '' ? (int) $amount : null,
            'notes' => ($data['notes'] ?? null) ? mb_substr(trim((string) $data['notes']), 0, 255) : null,
        ];
    }

    private function current(Beneficiary $b): array
    {
        return [
            'name' => $b->name, 'reference' => $b->reference, 'channel' => $b->channel, 'operator' => $b->operator?->value,
            'bank_name' => $b->bankName(), 'account_number' => $b->account_number, 'group_id' => $b->group_id,
            'phone' => $b->phone, 'default_amount' => $b->default_amount, 'notes' => $b->notes,
        ];
    }

    /** CSV columns: name, account, network | bank, reference, group, phone, amount. A bank name makes it a bank row. */
    private function fromCsv(array $row): array
    {
        $bank = $row['bank'] ?? null;
        $network = $row['network'] ?? null;
        $operator = $network ? MobileOperator::tryFromProvider($network) : null;
        if ($network && ! $operator && ! $bank) {
            throw ValidationException::withMessages(['network' => "Unknown network \"{$network}\"."]);
        }

        return [
            'name' => $row['name'] ?? null,
            'channel' => $bank ? 'bank' : 'mobile_money',
            'operator' => $operator?->value,
            'bank_name' => $bank,
            'account_number' => $row['account'] ?? '',
            'reference' => $row['reference'] ?? null,
            'phone' => $row['phone'] ?? null,
            'default_amount' => isset($row['amount']) && $row['amount'] !== '' ? preg_replace('/[^\d]/', '', (string) $row['amount']) : null,
        ];
    }

    private function assertUnique(Business $business, string $destination, ?string $except = null): void
    {
        $other = $business->beneficiaries()->where('destination', $destination)->when($except, fn ($q) => $q->whereKeyNot($except))->first();
        if ($other) {
            throw ValidationException::withMessages(['account_number' => "This account is already saved as {$other->name}."]);
        }
    }
}

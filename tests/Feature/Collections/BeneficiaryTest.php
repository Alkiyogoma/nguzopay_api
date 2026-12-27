<?php

namespace Tests\Feature\Collections;

use App\Domain\Business\Enums\StaffRole;
use App\Domain\Identity\Models\User;
use App\Domain\Payouts\Models\Beneficiary;
use App\Domain\Payouts\Services\NameLookup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Saved recipients, groups, name checks and CSV import (P3-1, D-050). */
class BeneficiaryTest extends CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config(['nguzopay.payouts.name_lookup_stub' => true]);
    }

    private function add(array $data = []): array
    {
        return $this->postJson($this->url('beneficiaries'), $data + [
            'name' => 'Asha Mussa', 'channel' => 'mobile_money', 'account_number' => '0689 000 809', 'reference' => 'EMP-001',
        ])->assertCreated()->json();
    }

    public function test_new_saved_recipient_has_a_cooling_period(): void
    {
        config(['nguzopay.payouts.cooldown' => 60]);
        $contact = $this->add()['data'];
        $this->postJson($this->url('payouts'), ['beneficiary_id' => $contact['id'], 'amount' => 30000, 'confirm_password' => 'password123'])
            ->assertJsonValidationErrors('beneficiary_id');
        $this->assertDatabaseCount('payouts', 0);
    }

    public function test_a_beneficiary_is_normalised_name_checked_and_unique(): void
    {
        $res = $this->add(['default_amount' => 450_000]);
        $this->assertSame('255689000809', $res['data']['account_number']);
        $this->assertSame('airtel', $res['data']['operator']);
        $this->assertSame('Airtel Money', $res['data']['via']);
        $this->assertSame('matched', $res['data']['name_check']);
        $this->assertSame('ASHA MUSSA', $res['data']['registered_name']);
        $this->assertSame('Added', $res['history'][0]['label']);

        // Same wallet typed another way is the same beneficiary.
        $this->postJson($this->url('beneficiaries'), ['name' => 'A. Mussa', 'channel' => 'mobile_money', 'account_number' => '+255689000809'])
            ->assertJsonValidationErrors(['account_number' => 'already saved as Asha Mussa']);

        $bank = $this->add(['name' => 'Juma Supplies Ltd', 'channel' => 'bank', 'bank_name' => 'CRDB Bank PLC', 'account_number' => '0150 1234 5678', 'reference' => 'SUP-9'])['data'];
        $this->assertSame('CRDB', $bank['bank_code']);
        $this->assertSame('015012345678', $bank['account_number']);

        $this->postJson($this->url('beneficiaries'), ['name' => 'X', 'channel' => 'bank', 'bank_name' => 'Nowhere Bank', 'account_number' => '12345678'])
            ->assertJsonValidationErrors('bank_name');
        $this->postJson($this->url('beneficiaries'), ['name' => 'X', 'channel' => 'mobile_money', 'account_number' => '12'])
            ->assertJsonValidationErrors('recipient_account');

        $list = $this->getJson($this->url('beneficiaries'))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('counts.active', 2);
        $this->assertSame(2, collect($list->json('summary'))->firstWhere('key', 'matched')['value']);
        $this->getJson($this->url('beneficiaries?channel=bank'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Juma Supplies Ltd');
        $this->getJson($this->url('beneficiaries?q=0689000809'))->assertJsonCount(1, 'data');
        $this->getJson($this->url('beneficiaries?q=EMP-001'))->assertJsonCount(1, 'data');
        $this->getJson($this->url('reports/beneficiaries/export?format=json&channel=bank'))
            ->assertJsonPath('data.rows.0.name', 'Juma Supplies Ltd')->assertJsonPath('data.filters.1', 'Channel: Bank');
    }

    public function test_name_check_results_and_attention_filter(): void
    {
        $this->add(['name' => 'Wrong Person', 'account_number' => '0689009999']);
        $this->add(['name' => 'Nobody', 'account_number' => '0689000000']);
        $ok = $this->add(['name' => 'Asha Mussa'])['data'];

        $rows = collect($this->getJson($this->url('beneficiaries'))->json('data'))->keyBy('name');
        $this->assertSame('mismatch', $rows['Wrong Person']['name_check']);
        $this->assertSame('JOHN DOE', $rows['Wrong Person']['registered_name']);
        $this->assertSame('not_found', $rows['Nobody']['name_check']);

        $this->getJson($this->url('beneficiaries?name_check=attention'))->assertJsonCount(2, 'data');
        $this->postJson($this->url("beneficiaries/{$ok['id']}/name-check"))->assertOk()
            ->assertJsonPath('data.name_check', 'matched')->assertJsonPath('history.0.label', 'Name checked');
        $this->postJson($this->url('beneficiaries/name-check'), ['ids' => $rows->pluck('id')->all()])
            ->assertOk()->assertJsonPath('checked', 3)->assertJsonPath('results.mismatch', 1);

        // A failed lookup is an error status, never a 200 with the failure in the body.
        $this->postJson($this->url("beneficiaries/{$rows['Nobody']['id']}/name-check"))->assertUnprocessable()
            ->assertJsonPath('code', 'name_check_failed')->assertJsonPath('message', 'No account found (test).')
            ->assertJsonPath('data.data.name_check', 'not_found');
    }

    public function test_real_lookup_uses_azampay_for_its_wallets_and_reports_the_rest_unavailable(): void
    {
        config([
            'nguzopay.payouts.name_lookup_stub' => false,
            'nguzopay.payments.azampay.client_id' => 'client-1',
            'nguzopay.payments.azampay.client_secret' => 'secret-1',
            'nguzopay.payments.azampay.disbursement.checksum_public_key' => openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key'],
            'nguzopay.payments.azampay.disbursement.lookup_checksum_fields' => ['bankName', 'accountNumber'],
        ]);
        Http::fake([
            'authenticator-sandbox.azampay.co.tz/*' => Http::response(['data' => ['accessToken' => 'jwt-1', 'expire' => now()->addHour()->toIso8601String()], 'success' => true]),
            'api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/namelookup' => Http::response(['name' => 'ASHA J MUSSA', 'status' => true, 'statusCode' => 200]),
        ]);

        $this->assertSame('matched', $this->add()['data']['name_check']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/namelookup') && $r['bankName'] === 'airtel' && $r['accountNumber'] === '255689000809');

        // M-Pesa and banks: nobody to ask (Snippe has no lookup; Azampay banks are off by default).
        $mpesa = $this->add(['name' => 'Juma', 'account_number' => '0754000111'])['data'];
        $this->assertSame('unavailable', $mpesa['name_check']);
        $bank = $this->add(['name' => 'Neema', 'channel' => 'bank', 'bank_name' => 'Azania Bank', 'account_number' => '123456789'])['data'];
        $this->assertSame('unavailable', $bank['name_check']);

        config(['nguzopay.payments.azampay.disbursement.lookup_banks' => true]);
        $this->postJson($this->url("beneficiaries/{$bank['id']}/name-check"))->assertJsonPath('data.name_check', 'mismatch');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/namelookup') && $r['bankName'] === 'Azania Bank' && $r['accountNumber'] === '123456789');
    }

    public function test_names_compare_by_shared_words(): void
    {
        $this->assertTrue(NameLookup::same('ASHA MUSSA', 'Asha J. Mussa'));
        $this->assertTrue(NameLookup::same('Juma Ali Hassan', 'juma hassan'));
        $this->assertTrue(NameLookup::same('MUSSA', 'Mussa'));
        $this->assertFalse(NameLookup::same('JOHN DOE', 'Asha Mussa'));
        $this->assertFalse(NameLookup::same('Asha Juma', 'Asha Mussa'));
    }

    public function test_changing_the_account_needs_step_up_and_checks_again(): void
    {
        $b = $this->add()['data'];

        // Notes and amount: no step-up.
        $this->patchJson($this->url("beneficiaries/{$b['id']}"), ['notes' => 'Head teacher', 'default_amount' => 500_000])
            ->assertOk()->assertJsonPath('data.notes', 'Head teacher')->assertJsonPath('data.name_check', 'matched');
        // Same number typed differently: not a change.
        $this->patchJson($this->url("beneficiaries/{$b['id']}"), ['account_number' => '+255 689 000 809'])->assertOk();

        // Another wallet: step-up required.
        $this->patchJson($this->url("beneficiaries/{$b['id']}"), ['account_number' => '0689009999'])->assertJsonValidationErrors('confirm_password');
        $res = $this->patchJson($this->url("beneficiaries/{$b['id']}"), ['account_number' => '0689009999', 'confirm_password' => 'password123'])->assertOk();
        $res->assertJsonPath('data.account_number', '255689009999')->assertJsonPath('data.name_check', 'mismatch');
        $this->assertContains('Account changed', collect($res->json('history'))->pluck('label')->all());
    }

    public function test_archived_beneficiaries_are_hidden_and_cannot_be_paid(): void
    {
        $b = $this->add()['data'];
        $this->postJson($this->url("beneficiaries/{$b['id']}/archive"))->assertOk()->assertJsonPath('data.archived', true);

        $this->getJson($this->url('beneficiaries'))->assertJsonCount(0, 'data')->assertJsonPath('counts.archived', 1);
        $this->getJson($this->url('beneficiaries?state=archived'))->assertJsonCount(1, 'data');
        $this->postJson($this->url('payouts'), ['confirm_password' => 'password123', 'amount' => 10_000, 'beneficiary_id' => $b['id']])
            ->assertJsonValidationErrors('beneficiary_id');

        $this->postJson($this->url("beneficiaries/{$b['id']}/restore"))->assertOk()->assertJsonPath('data.archived', false);
    }

    public function test_a_withdrawal_to_a_beneficiary_uses_its_saved_account(): void
    {
        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 50_000])->json('data');
        $this->simulate($intent['id'])->assertOk();
        $b = $this->add(['name' => 'Juma Supplies Ltd', 'channel' => 'bank', 'bank_name' => 'NMB', 'account_number' => '20110012345'])['data'];

        // Typed account fields are ignored: the beneficiary decides where the money goes.
        $payout = $this->postJson($this->url('payouts'), ['confirm_password' => 'password123', 'amount' => 20_000, 'beneficiary_id' => $b['id'],
            'channel' => 'mobile_money', 'recipient_account' => '0689000809', 'recipient_name' => 'Someone else'])->assertCreated()->json('data');
        $this->assertSame($b['id'], $payout['beneficiary_id']);
        $this->assertSame('bank', $payout['channel']);
        $this->assertSame('NMB Bank', $payout['bank_name']);

        $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $this->postJson("/api/v1/admin/payouts/{$payout['id']}/complete", ['confirm_password' => 'password123', 'external_reference' => 'NMB-TX-1'])->assertOk();
        $this->signIn($this->owner);

        $detail = $this->getJson($this->url("beneficiaries/{$b['id']}"))->assertOk();
        $detail->assertJsonPath('data.paid_total', 20_000)->assertJsonPath('data.paid_count', 1)->assertJsonPath('payouts.0.reference', $payout['reference']);
        $this->assertSame(20_000, collect($this->getJson($this->url('beneficiaries'))->json('summary'))->firstWhere('key', 'paid')['value']);
    }

    public function test_import_previews_then_saves_new_rows_and_groups(): void
    {
        $this->add(['account_number' => '0689000809']);
        $rows = [
            ['name' => 'Asha Mussa', 'account' => '0689000809', 'network' => 'Airtel'],                      // already saved
            ['name' => 'Juma Ali', 'account' => '0754 111 222', 'network' => 'M-Pesa', 'group' => 'Teachers', 'amount' => '450,000', 'reference' => 'T-1'],
            ['name' => 'Neema John', 'account' => '0715111222', 'group' => 'teachers'],                       // network from prefix
            ['name' => 'Neema Twin', 'account' => '0715111222'],                                              // repeated in file
            ['name' => 'Supplier', 'account' => '0150123456', 'bank' => 'CRDB', 'group' => 'Suppliers'],
            ['name' => '', 'account' => '0715000333'],                                                        // no name
            ['name' => 'Bad', 'account' => '0715000444', 'network' => 'Vodafone UK'],                         // unknown network
        ];

        $preview = $this->postJson($this->url('beneficiaries/import'), ['dry_run' => true, 'rows' => $rows])->assertOk()->json('data');
        $this->assertSame(['new' => 3, 'duplicate' => 2, 'error' => 2], $preview['counts']);
        $this->assertSame('Already saved.', $preview['rows'][0]['message']);
        $this->assertSame('Repeated in this file.', $preview['rows'][3]['message']);
        $this->assertSame('Mixx by Yas', $preview['rows'][2]['via']);
        $this->assertSame(0, $preview['created']);
        $this->assertSame(1, Beneficiary::count());

        $this->postJson($this->url('beneficiaries/import'), ['rows' => $rows])->assertJsonValidationErrors('confirm_password');
        $done = $this->postJson($this->url('beneficiaries/import'), ['rows' => $rows, 'confirm_password' => 'password123'])->assertOk()->json('data');
        $this->assertSame(3, $done['created']);

        $groups = collect($this->getJson($this->url('beneficiary-groups'))->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(2, $groups['Teachers']['members']);         // "teachers" joined the same group
        $this->assertSame(450_000, $groups['Teachers']['usual_total']);
        $this->assertSame(1, $groups['Suppliers']['members']);
        $this->assertSame('unchecked', Beneficiary::where('name', 'Juma Ali')->value('name_check'));
    }

    public function test_groups_move_rename_and_delete_keep_members(): void
    {
        $staff = $this->postJson($this->url('beneficiary-groups'), ['name' => 'Staff'])->assertCreated()->json('data.id');
        $this->postJson($this->url('beneficiary-groups'), ['name' => 'Staff'])->assertJsonValidationErrors('name');
        $a = $this->add()['data'];
        $b = $this->add(['name' => 'Juma', 'account_number' => '0715111222'])['data'];

        $this->postJson($this->url('beneficiaries/move-group'), ['ids' => [$a['id'], $b['id']], 'group_id' => $staff])->assertJsonPath('moved', 2);
        $this->getJson($this->url("beneficiaries?group_id={$staff}"))->assertJsonCount(2, 'data');
        $this->patchJson($this->url("beneficiary-groups/{$staff}"), ['name' => 'Teachers'])->assertJsonPath('data.name', 'Teachers');

        $this->deleteJson($this->url("beneficiary-groups/{$staff}"))->assertOk()->assertJsonPath('beneficiaries', 2);
        $this->getJson($this->url('beneficiaries?group_id=none'))->assertJsonCount(2, 'data');
        $this->getJson($this->url('beneficiary-groups'))->assertJsonPath('ungrouped', 2);
    }

    public function test_viewers_can_see_but_not_change_and_changes_need_two_step(): void
    {
        $b = $this->add()['data'];

        $viewer = User::factory()->create(['two_factor_enabled' => true]);
        $this->business->members()->create(['user_id' => $viewer->id, 'role' => StaffRole::Viewer]);
        $this->signIn($viewer);
        $this->getJson($this->url('beneficiaries'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url("beneficiaries/{$b['id']}"))->assertOk();
        $this->postJson($this->url('beneficiaries'), ['name' => 'X', 'channel' => 'mobile_money', 'account_number' => '0715111222'])->assertForbidden();
        $this->postJson($this->url("beneficiaries/{$b['id']}/archive"))->assertForbidden();

        $this->owner->forceFill(['two_factor_enabled' => false])->save();
        $this->signIn($this->owner);
        $this->postJson($this->url('beneficiaries'), ['name' => 'X', 'channel' => 'mobile_money', 'account_number' => '0715111222'])->assertForbidden();

        // Another business can't reach it.
        $other = $this->businessWith($stranger = User::factory()->create(['two_factor_enabled' => true]), StaffRole::Owner, ['status' => 'active']);
        $this->signIn($stranger);
        $this->getJson("/api/v1/businesses/{$other->id}/beneficiaries/{$b['id']}")->assertNotFound();
    }
}

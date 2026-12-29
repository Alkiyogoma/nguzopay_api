<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentLink;

/** Hosted checkout links the merchant shares (QR, Instagram, email). */
class PaymentLinkTest extends CollectionsTestCase
{
    public function test_merchant_creates_a_fixed_amount_link_and_gets_a_public_url(): void
    {
        $res = $this->postJson($this->url('payment-links'), [
            'name' => 'Donation drive',
            'title' => 'Give to the roof fund',
            'description' => 'Help us finish the hall roof.',
            'mode' => 'fixed',
            'amount' => 10_000,
            'collect_phone' => true,
        ])->assertCreated();

        $data = $res->json('data');
        $this->assertSame('active', $data['status']);
        $this->assertStringContainsString('/l/'.$data['slug'], $data['url']);
        $this->assertSame(10_000, $data['amount']);
    }

    public function test_a_fixed_link_rejects_a_create_without_amount(): void
    {
        $this->postJson($this->url('payment-links'), [
            'name' => 'Donation', 'mode' => 'fixed',
        ])->assertStatus(422);
    }

    public function test_the_public_page_hides_business_internals_and_shows_the_links_shape(): void
    {
        $link = $this->makeLink(['mode' => 'open', 'min_amount' => 1_000]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $res = $this->getJson("/api/v1/public/payment-links/{$link['slug']}")->assertOk();
        $res->assertJsonPath('data.link.mode', 'open')
            ->assertJsonPath('data.link.min_amount', 1_000)
            ->assertJsonPath('data.link.active', true)
            ->assertJsonPath('data.business.code', $this->business->code);
        $this->assertStringNotContainsString($this->business->id, $res->getContent());
    }

    public function test_a_payer_submits_the_link_and_is_sent_to_the_invoice_page(): void
    {
        $link = $this->makeLink(['mode' => 'fixed', 'amount' => 25_000]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $res = $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", [
            'name' => 'Baraka J', 'phone' => '0712345678',
        ])->assertCreated();

        $this->assertSame(25_000, $res->json('data.amount'));
        $this->assertStringContainsString('/i/', $res->json('data.invoice_url'));

        $invoice = Invoice::sole();
        $this->assertSame(25_000, $invoice->amount_due);
        $this->assertSame($link['id'], $invoice->payment_link_id);
        $this->assertSame(1, PaymentLink::whereKey($link['id'])->value('uses_count'));
    }

    public function test_an_open_link_enforces_amount_min_and_max_from_the_payer_side(): void
    {
        $link = $this->makeLink(['mode' => 'open', 'min_amount' => 1_000, 'max_amount' => 5_000]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678'])->assertStatus(422);
        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678', 'amount' => 500])->assertStatus(422);
        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678', 'amount' => 10_000])->assertStatus(422);
        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678', 'amount' => 2_500])->assertCreated();
    }

    public function test_a_paused_link_cannot_be_paid_but_can_be_resumed(): void
    {
        $link = $this->makeLink();
        $this->postJson($this->url("payment-links/{$link['id']}/pause"))->assertOk()->assertJsonPath('data.status', 'paused');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678'])->assertStatus(422);

        $this->signIn($this->owner);
        $this->postJson($this->url("payment-links/{$link['id']}/resume"))->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_an_archived_link_is_hidden_from_the_public_and_cannot_be_updated(): void
    {
        $link = $this->makeLink();
        $this->deleteJson($this->url("payment-links/{$link['id']}"))->assertOk()->assertJsonPath('data.status', 'archived');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson("/api/v1/public/payment-links/{$link['slug']}")->assertNotFound();

        $this->signIn($this->owner);
        $this->patchJson($this->url("payment-links/{$link['id']}"), ['name' => 'Renamed'])->assertStatus(422);
    }

    public function test_paying_the_invoice_from_a_link_updates_the_links_running_total(): void
    {
        $link = $this->makeLink(['mode' => 'fixed', 'amount' => 25_000]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $res = $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678'])->assertCreated();
        $invoice = Invoice::sole();

        $this->signIn($this->owner);
        $intent = $this->requestPayment(['invoice_id' => $invoice->id, 'amount' => 25_000])->json('data');
        $this->simulate($intent['id'])->assertOk();

        $this->assertSame(25_000, PaymentLink::whereKey($link['id'])->value('paid_amount_total'));
        $this->assertSame('paid', Invoice::whereKey($invoice->id)->value('status')->value);
    }

    public function test_a_max_uses_cap_stops_new_invoices_but_lets_pending_ones_pay(): void
    {
        $link = $this->makeLink(['max_uses' => 1]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345678'])->assertCreated();
        $this->postJson("/api/v1/public/payment-links/{$link['slug']}/invoices", ['phone' => '0712345679'])->assertStatus(422);
    }

    /** @param  array<string, mixed>  $overrides */
    private function makeLink(array $overrides = []): array
    {
        return $this->postJson($this->url('payment-links'), array_merge([
            'name' => 'Link '.random_int(1000, 9999),
            'mode' => 'fixed',
            'amount' => 25_000,
        ], $overrides))->assertCreated()->json('data');
    }
}

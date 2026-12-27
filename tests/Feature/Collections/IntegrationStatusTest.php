<?php

namespace Tests\Feature\Collections;

use App\Domain\Identity\Models\User;

class IntegrationStatusTest extends CollectionsTestCase
{
    public function test_admins_see_readiness_and_partner_urls_but_never_secrets(): void
    {
        config([
            'nguzopay.payments.azampay.client_secret' => 'super-secret-value-123',
            'nguzopay.payments.azampay_billpay.secret' => 'billpay-secret-456',
            'nguzopay.payments.azampay_billpay.user_id' => 'azampay',
        ]);

        $this->getJson('/api/v1/admin/integrations')->assertForbidden();

        $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $response = $this->getJson('/api/v1/admin/integrations')->assertOk();
        $rows = collect($response->json('data'))->keyBy('key');

        $this->assertStringNotContainsString('super-secret-value-123', $response->getContent());
        $this->assertStringNotContainsString('billpay-secret-456', $response->getContent());

        $this->assertTrue($rows['azampay_billpay']['ready']);
        $this->assertStringEndsWith('/api/v1/billers/azampay/payment', $rows['azampay_billpay']['urls']['Payment']);
        $this->assertFalse($rows['azampay_disburse']['enabled']);
        $this->assertContains('AZAMPAY_CHECKSUM_PUBLIC_KEY', $rows['azampay_disburse']['missing']);
        $this->assertContains('AZAMPAY_BANK_CHECKOUT', $rows['azampay_bank']['missing']);
        $this->assertContains('PAYMENTS_PROVIDERS (add selcom)', $rows['selcom']['missing']);
        $this->assertContains('AZAMPAY_APP_NAME', $rows['azampay']['missing']);
    }
}

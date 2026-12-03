<?php

namespace App\Domain\Platform\Services;

use App\Domain\Collections\Billers\AzampayBillPayAuth;
use App\Domain\Collections\Providers\ProviderRegistry;

/**
 * What NGUZO operations need to see about each integration: switched on, ready,
 * what is missing, and the URLs to give the partner. Only booleans and setting
 * names are reported, never a secret or its length.
 */
class IntegrationStatus
{
    public function __construct(private readonly ProviderRegistry $providers) {}

    /** @return list<array{key: string, name: string, kind: string, enabled: bool, ready: bool, missing: list<string>, urls: array<string, string>, notes: list<string>}> */
    public function all(): array
    {
        $p = 'nguzopay.payments.';
        $webhooks = rtrim((string) config($p.'webhook_base_url'), '/').'/api/v1';
        $api = rtrim((string) config('app.url'), '/').'/api/v1';
        $enabled = fn (string $code) => $this->providers->isEnabled($code);
        // A provider is switched on by listing it in PAYMENTS_PROVIDERS.
        $listed = fn (string $code) => $enabled($code) ? [] : ["PAYMENTS_PROVIDERS (add {$code})"];
        $azampayCredentials = $this->missing($p.'azampay', ['app_name' => 'AZAMPAY_APP_NAME', 'client_id' => 'AZAMPAY_CLIENT_ID', 'client_secret' => 'AZAMPAY_CLIENT_SECRET', 'api_key' => 'AZAMPAY_API_KEY']);
        $disbursement = $p.'azampay.disbursement';

        return [
            $this->row('azampay', 'Azampay mobile money', 'collections', $enabled('azampay'), [...$listed('azampay'), ...$azampayCredentials],
                ['Checkout callback' => "{$webhooks}/webhooks/azampay"],
                config($p.'azampay.public_key') ? [] : ['Callback key is fetched from Azampay daily (none pinned).']),
            $this->row('azampay_bank', 'Azampay bank checkout', 'collections',
                $enabled('azampay') && (bool) config($p.'azampay.bank_checkout'),
                [...$listed('azampay'), ...$azampayCredentials, ...(config($p.'azampay.bank_checkout') ? [] : ['AZAMPAY_BANK_CHECKOUT'])],
                ['Same callback as mobile money' => "{$webhooks}/webhooks/azampay"],
                ['Payers debit CRDB/NMB accounts with a one-time code (D-032).']),
            $this->row('azampay_billpay', 'Azampay Bill Pay', 'biller', AzampayBillPayAuth::fromConfig()->configured(),
                $this->missing($p.'azampay_billpay', ['secret' => 'AZAMPAY_BILLPAY_SECRET', 'user_id' => 'AZAMPAY_BILLPAY_USER_ID']),
                [
                    'Name lookup' => "{$api}/billers/azampay/name-lookup",
                    'Payment' => "{$api}/billers/azampay/payment",
                    'Status check' => "{$api}/billers/azampay/status-check",
                ],
                config($p.'azampay_billpay.allowed_ips') ? [] : ['No source-IP list set (AZAMPAY_BILLPAY_ALLOWED_IPS).']),
            $this->row('azampay_disburse', 'Azampay disbursements', 'payouts', (bool) config($disbursement.'.enabled'),
                [
                    ...$azampayCredentials,
                    ...$this->missing($disbursement, ['checksum_public_key' => 'AZAMPAY_CHECKSUM_PUBLIC_KEY', 'checksum_fields' => 'AZAMPAY_CHECKSUM_FIELDS', 'lookup_checksum_fields' => 'AZAMPAY_LOOKUP_CHECKSUM_FIELDS', 'source_account' => 'AZAMPAY_SOURCE_ACCOUNT']),
                    ...(config($disbursement.'.enabled') ? [] : ['AZAMPAY_DISBURSEMENT']),
                ],
                ['Disbursement callback' => "{$webhooks}/webhooks/azampay-disburse"],
                ['Wallets only: Airtel, Mixx by Yas, AzamPesa (D-033).', ...(config($disbursement.'.callback_ips') ? [] : ['No callback IP list set (AZAMPAY_DISBURSEMENT_CALLBACK_IPS).'])]),
            $this->row('snippe', 'Snippe mobile money', 'collections', $enabled('snippe'),
                [...$listed('snippe'), ...$this->missing($p.'snippe', ['api_key' => 'SNIPPE_API_KEY', 'webhook_secret' => 'SNIPPE_WEBHOOK_SECRET'])],
                ['Webhook' => "{$webhooks}/webhooks/snippe"], [
                    'Sandbox only until the BoT licence is confirmed (D-017).',
                    ...(config($p.'snippe.fallback_email') ? [] : ['No SNIPPE_FALLBACK_EMAIL: Snippe refuses payers without an email when neither the customer nor the business has one.']),
                ]),
            $this->row('snippe_payouts', 'Snippe payouts', 'payouts', (bool) config($p.'snippe.payouts_enabled'),
                [
                    ...$this->missing($p.'snippe', ['api_key' => 'SNIPPE_API_KEY', 'webhook_secret' => 'SNIPPE_WEBHOOK_SECRET']),
                    ...(config($p.'snippe.payouts_enabled') ? [] : ['SNIPPE_PAYOUTS_ENABLED']),
                ],
                ['Payout webhook (sent with each payout)' => "{$webhooks}/webhooks/snippe-payouts"],
                ['Airtel Money, Mixx by Yas, HaloPesa and 40+ banks, from the Snippe balance (D-042).', 'The API key needs the disbursement:read and disbursement:create scopes.']),
            $this->row('selcom', 'Selcom mobile money', 'collections', $enabled('selcom'),
                [...$listed('selcom'), ...$this->missing($p.'selcom', ['vendor' => 'SELCOM_VENDOR', 'api_key' => 'SELCOM_API_KEY', 'api_secret' => 'SELCOM_API_SECRET'])],
                ['Webhook (per order)' => "{$webhooks}/webhooks/selcom"], []),
            $this->row('nmb', 'NMB bill payments', 'biller', (bool) config($p.'nmb.bearer_token'),
                $this->missing($p.'nmb', ['bearer_token' => 'NMB_BEARER_TOKEN', 'collection_account' => 'NMB_COLLECTION_ACCOUNT', 'product_code' => 'NMB_PRODUCT_CODE']),
                ['Inquiry' => "{$api}/billers/nmb/inquiry", 'Payment notification' => "{$api}/billers/nmb/payment-notification"],
                config($p.'nmb.allowed_ips') ? [] : ['No source-IP list set (NMB_ALLOWED_IPS).']),
            $this->row('crdb', 'CRDB bill payments', 'biller', (bool) config($p.'crdb.institution_id'),
                [
                    ...$this->missing($p.'crdb', ['institution_id' => 'CRDB_INSTITUTION_ID']),
                    ...(config($p.'crdb.public_key') || config($p.'crdb.public_key_path') ? [] : ['CRDB_PUBLIC_KEY']),
                ],
                ['Verify and pay' => "{$api}/billers/crdb"],
                config($p.'crdb.allowed_ips') ? [] : ['No source-IP list set (CRDB_ALLOWED_IPS).']),
            $this->row('darsms', 'DarSMS', 'sms', config('nguzopay.sms.driver') === 'darsms',
                $this->missing('nguzopay.sms.darsms', ['api_key' => 'DARSMS_API_KEY']), [],
                config('nguzopay.sms.driver') === 'darsms' ? [] : ['SMS are written to the log (SMS_DRIVER=log).']),
        ];
    }

    /** @param array<string, string> $settings config key => env name */
    private function missing(string $prefix, array $settings): array
    {
        return array_values(array_filter(array_map(
            fn (string $key, string $env) => blank(config("{$prefix}.{$key}")) ? $env : null,
            array_keys($settings), $settings,
        )));
    }

    private function row(string $key, string $name, string $kind, bool $enabled, array $missing, array $urls, array $notes): array
    {
        $missing = array_values(array_unique($missing));

        return [
            'key' => $key,
            'name' => $name,
            'kind' => $kind,
            'enabled' => $enabled,
            'ready' => $enabled && $missing === [],
            'missing' => $missing,
            'urls' => $urls,
            'notes' => array_values($notes),
        ];
    }
}

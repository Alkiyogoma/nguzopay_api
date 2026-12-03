<?php

namespace App\Domain\Collections\Connections;

/**
 * The payment providers a business can choose (D-043). Labels are short: they are
 * shown as-is in the portal's setup steps.
 */
final class ProviderCatalog
{
    /**
     * own: the business may use its own account and keys.
     * payouts: own-account payouts can be sent through NguzoPay.
     * fields: own-account keys (secret ones are never shown back).
     */
    public const ALL = [
        'snippe' => [
            'name' => 'Snippe',
            'kind' => 'mobile_money',
            'summary' => 'M-Pesa, Airtel, Mixx, HaloPesa',
            'own' => true,
            'payouts' => true,
            'fields' => [
                ['key' => 'api_key', 'label' => 'API key', 'secret' => true, 'required' => true],
                ['key' => 'webhook_secret', 'label' => 'Webhook secret', 'secret' => true, 'required' => true],
            ],
        ],
        'selcom' => [
            'name' => 'Selcom',
            'kind' => 'mobile_money',
            'summary' => 'M-Pesa, Airtel, Mixx, HaloPesa',
            'own' => true,
            'payouts' => false,
            'fields' => [
                ['key' => 'vendor', 'label' => 'Vendor ID', 'secret' => false, 'required' => true],
                ['key' => 'api_key', 'label' => 'API key', 'secret' => true, 'required' => true],
                ['key' => 'api_secret', 'label' => 'API secret', 'secret' => true, 'required' => true],
            ],
        ],
        'azampay' => [
            'name' => 'Azampay',
            'kind' => 'mobile_money',
            'summary' => 'AzamPesa, Airtel, Mixx, HaloPesa',
            'own' => true,
            'payouts' => true,
            'fields' => [
                ['key' => 'app_name', 'label' => 'App name', 'secret' => false, 'required' => true],
                ['key' => 'client_id', 'label' => 'Client ID', 'secret' => false, 'required' => true],
                ['key' => 'client_secret', 'label' => 'Client secret', 'secret' => true, 'required' => true],
                ['key' => 'api_key', 'label' => 'API key', 'secret' => true, 'required' => false],
                ['key' => 'disbursement.checksum_public_key', 'label' => 'Payout checksum key', 'secret' => true, 'required' => false, 'payouts' => true],
                ['key' => 'disbursement.checksum_fields', 'label' => 'Payout checksum fields', 'secret' => false, 'required' => false, 'payouts' => true],
                ['key' => 'disbursement.lookup_checksum_fields', 'label' => 'Name lookup checksum fields', 'secret' => false, 'required' => false, 'payouts' => true],
                ['key' => 'disbursement.source_account', 'label' => 'Payout wallet number', 'secret' => false, 'required' => false, 'payouts' => true],
            ],
        ],
        'crdb' => [
            'name' => 'CRDB Bank',
            'kind' => 'bank',
            'summary' => 'Control number at CRDB',
            'own' => false,
            'payouts' => false,
            'fields' => [],
        ],
        'nmb' => [
            'name' => 'NMB Bank',
            'kind' => 'bank',
            'summary' => 'Control number at NMB',
            'own' => false,
            'payouts' => false,
            'fields' => [],
        ],
        'mock' => [
            'name' => 'Test network',
            'kind' => 'mobile_money',
            'summary' => 'Sandbox only, no real money',
            'own' => false,
            'payouts' => false,
            'fields' => [],
        ],
    ];

    /** Providers that send a mobile-money prompt. */
    public const MOBILE = ['snippe', 'selcom', 'azampay', 'mock'];

    public static function get(string $code): ?array
    {
        return self::ALL[$code] ?? null;
    }

    /** @return list<string> */
    public static function fieldKeys(string $code): array
    {
        return array_column(self::ALL[$code]['fields'] ?? [], 'key');
    }

    /** @return list<string> */
    public static function secretKeys(string $code): array
    {
        return array_column(array_filter(self::ALL[$code]['fields'] ?? [], fn ($f) => $f['secret']), 'key');
    }

    /** @return list<string> */
    public static function requiredKeys(string $code): array
    {
        return array_column(array_filter(self::ALL[$code]['fields'] ?? [], fn ($f) => $f['required']), 'key');
    }
}

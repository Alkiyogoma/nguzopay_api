<?php

namespace App\Domain\Platform\Services;

/**
 * Settings that must hold before NguzoPay handles real money (D-035).
 * Reports names and problems only, never secret values.
 * Used by `php artisan nguzopay:security-check` (run it in every deploy).
 */
class SecurityCheck
{
    /** @return list<array{check: string, ok: bool, detail: string}> */
    public function run(): array
    {
        $p = 'nguzopay.payments.';
        $https = fn (?string $url) => is_string($url) && str_starts_with($url, 'https://');
        $providers = (array) config($p.'providers');
        $proxies = (string) env('TRUSTED_PROXIES', '');
        $origins = (array) config('cors.allowed_origins');

        $checks = [
            ['APP_ENV is production', app()->isProduction(), 'Set APP_ENV=production.'],
            ['APP_DEBUG is off', ! config('app.debug'), 'Debug pages leak code, settings and data. Set APP_DEBUG=false.'],
            ['APP_KEY is set', filled(config('app.key')), 'Generate one with php artisan key:generate.'],
            ['APP_URL uses HTTPS', $https(config('app.url')), 'Serve the API over HTTPS only.'],
            ['FRONTEND_URL uses HTTPS', $https(config('nguzopay.frontend_url')), 'Reset, verification and OAuth links must use HTTPS.'],
            ['CORS allows only HTTPS portal origins', $origins !== [] && collect($origins)->every(fn ($o) => $o !== '*' && $https($o)), 'Set CORS_ALLOWED_ORIGINS to the portal\'s https:// origin.'],
            ['TRUSTED_PROXIES is an explicit list', $proxies !== '' && ! str_contains($proxies, '*'), 'List the portal/load-balancer addresses; "*" lets anyone fake their IP.'],
            ['Vault key is set', filled((config('nguzopay.vault.keys') ?? [])[config('nguzopay.vault.active_key')] ?? null), 'Generate one with php artisan vault:key.'],
            ['SMS is sent for real', config('nguzopay.sms.driver') !== 'log', 'SMS_DRIVER=log writes sign-in codes to the log file.'],
            ['Mock provider is off', ! in_array('mock', $providers, true), 'Remove "mock" from PAYMENTS_PROVIDERS.'],
            ['Only active businesses collect', (bool) config($p.'require_active_business'), 'Set PAYMENTS_REQUIRE_ACTIVE_BUSINESS=true.'],
            ['Snippe callbacks need a timestamp', ! config($p.'snippe.accept_legacy_signature'), 'Set SNIPPE_ACCEPT_LEGACY_SIGNATURE=false: Snippe signs "{timestamp}.{body}" (replay protection).'],
            ['Webhooks cannot reach private addresses', ! config('nguzopay.webhooks.allow_private_targets'), 'Set WEBHOOKS_ALLOW_PRIVATE_TARGETS=false (it lets merchant webhooks reach internal services).'],
            ['Idle sessions sign out', (int) config('nguzopay.auth.idle_timeout_minutes') > 0, 'Set AUTH_IDLE_TIMEOUT_MINUTES (default 120).'],
            ['Portal sessions are at most 7 days', (int) config('nguzopay.auth.token_ttl_minutes') <= 60 * 24 * 7, 'Lower AUTH_TOKEN_TTL_MINUTES.'],
            ['Password hashing cost ≥ 12', (int) config('hashing.bcrypt.rounds', 12) >= 12, 'Set BCRYPT_ROUNDS=12 or more.'],
        ];

        $portalSecret = (string) config('nguzopay.portal.proxy_secret');
        if ($portalSecret !== '') {
            $checks[] = ['Portal proxy secret is long enough', strlen($portalSecret) >= 32, 'PORTAL_PROXY_SECRET lets the caller choose its IP: use at least 32 random characters (openssl rand -hex 32).'];
        }

        if (in_array('azampay', $providers, true) && ! config($p.'azampay.require_signature')) {
            $checks[] = ['Unsigned Azampay callbacks are limited to Azampay\'s addresses', (array) config($p.'azampay.callback_ips') !== [], 'Set AZAMPAY_CALLBACK_IPS to Azampay\'s callback addresses (or AZAMPAY_REQUIRE_SIGNATURE=true once Azampay signs callbacks).'];
        }

        if (in_array('snippe', $providers, true)) {
            $checks[] = ['Snippe webhook secret is set', filled(config($p.'snippe.webhook_secret')), 'Set SNIPPE_WEBHOOK_SECRET (Snippe dashboard → Settings → Webhook Secret); without it every Snippe callback is refused.'];
        }

        // Bank billers configured without a source-IP list are refused in production (EnsureBillerSource).
        foreach (['crdb' => filled(config($p.'crdb.institution_id')), 'nmb' => filled(config($p.'nmb.bearer_token'))] as $bank => $configured) {
            if ($configured) {
                $checks[] = [strtoupper($bank).' source IPs are listed', (array) config($p.$bank.'.allowed_ips') !== [], 'Set '.strtoupper($bank).'_ALLOWED_IPS to the bank\'s VPN addresses.'];
            }
        }

        return array_map(fn ($c) => ['check' => $c[0], 'ok' => (bool) $c[1], 'detail' => $c[1] ? '' : $c[2]], $checks);
    }
}

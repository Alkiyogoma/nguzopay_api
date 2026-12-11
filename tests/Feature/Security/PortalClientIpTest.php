<?php

namespace Tests\Feature\Security;

use App\Domain\Platform\Services\SecurityCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** D-046: the portal on Vercel passes the browser's IP with a shared secret. */
class PortalClientIpTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a3f1c9e07b5d42e8a6c1f0b9d7e4a2c5f8b3d6e9a1c4f7b0d2e5a8c1f4b7d0e3';

    protected function setUp(): void
    {
        parent::setUp();
        config(['nguzopay.portal.proxy_secret' => self::SECRET]);
        Route::get('/_test/ip', fn (Request $request) => [
            'ip' => $request->ip(),
            'secret_seen' => $request->headers->has('X-NguzoPay-Proxy-Secret') || $request->server->has('HTTP_X_NGUZOPAY_PROXY_SECRET'),
        ]);
    }

    private function ipFor(array $headers, string $remote = '76.76.21.9'): array
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $remote])->getJson('/_test/ip', $headers)->assertOk()->json();
    }

    public function test_the_browser_ip_is_used_when_the_secret_matches(): void
    {
        $seen = $this->ipFor(['X-NguzoPay-Proxy-Secret' => self::SECRET, 'X-NguzoPay-Client-IP' => '41.59.10.20']);

        $this->assertSame('41.59.10.20', $seen['ip']);
        $this->assertFalse($seen['secret_seen'], 'The secret must not reach controllers or logs.');
    }

    public function test_ipv6_addresses_are_accepted(): void
    {
        $this->assertSame('2c0f:fe38:2405::1', $this->ipFor(['X-NguzoPay-Proxy-Secret' => self::SECRET, 'X-NguzoPay-Client-IP' => '2c0f:fe38:2405::1'])['ip']);
    }

    public function test_a_wrong_or_missing_secret_keeps_the_callers_own_address(): void
    {
        $this->assertSame('76.76.21.9', $this->ipFor(['X-NguzoPay-Proxy-Secret' => 'guess', 'X-NguzoPay-Client-IP' => '41.59.10.20'])['ip']);
        $this->assertSame('76.76.21.9', $this->ipFor(['X-NguzoPay-Client-IP' => '41.59.10.20'])['ip']);
    }

    public function test_an_invalid_ip_is_ignored(): void
    {
        $this->assertSame('76.76.21.9', $this->ipFor(['X-NguzoPay-Proxy-Secret' => self::SECRET, 'X-NguzoPay-Client-IP' => '41.59.10.20, 1.2.3.4'])['ip']);
    }

    public function test_nothing_is_trusted_when_no_secret_is_configured(): void
    {
        config(['nguzopay.portal.proxy_secret' => '']);

        $this->assertSame('76.76.21.9', $this->ipFor(['X-NguzoPay-Proxy-Secret' => '', 'X-NguzoPay-Client-IP' => '41.59.10.20'])['ip']);
    }

    public function test_a_forwarded_for_chain_cannot_override_the_portal_ip(): void
    {
        // Even from a trusted proxy address, the secret-backed IP wins over X-Forwarded-For.
        $seen = $this->ipFor(['X-NguzoPay-Proxy-Secret' => self::SECRET, 'X-NguzoPay-Client-IP' => '41.59.10.20', 'X-Forwarded-For' => '9.9.9.9'], '127.0.0.1');

        $this->assertSame('41.59.10.20', $seen['ip']);
    }

    public function test_sign_in_rate_limit_counts_each_browser_separately(): void
    {
        $attempt = fn (string $ip, int $n) => $this->withServerVariables(['REMOTE_ADDR' => '76.76.21.9'])
            ->postJson('/api/v1/auth/login', ['email' => "user{$n}@example.com", 'password' => 'wrong-password'], [
                'X-NguzoPay-Proxy-Secret' => self::SECRET, 'X-NguzoPay-Client-IP' => $ip,
            ]);

        // Ten attempts from one browser use up its per-IP allowance…
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(422, $attempt('41.59.10.20', $i)->status());
        }
        $this->assertSame(429, $attempt('41.59.10.20', 10)->status());

        // …but another merchant behind the same Vercel address can still sign in.
        $this->assertSame(422, $attempt('41.59.10.21', 11)->status());
    }

    public function test_security_check_requires_a_long_secret(): void
    {
        config(['nguzopay.portal.proxy_secret' => 'short']);
        $row = collect(app(SecurityCheck::class)->run())->firstWhere('check', 'Portal proxy secret is long enough');

        $this->assertNotNull($row);
        $this->assertFalse($row['ok']);
    }
}

<?php

namespace App\Domain\Developers\Support;

/**
 * Guards merchant-supplied URLs we call (webhooks) against SSRF: HTTPS only, standard
 * ports, and every address the host resolves to must be public. The caller pins the
 * connection to the checked address (CURLOPT_RESOLVE), so DNS cannot change in between.
 */
class SafeUrl
{
    /**
     * @return array{host: string, port: int, ip: ?string} the address to pin, or null when private targets are allowed
     *
     * @throws UnsafeUrl
     */
    public static function check(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $allowPrivate = (bool) config('nguzopay.webhooks.allow_private_targets');

        if ($scheme !== 'https' && ! ($allowPrivate && $scheme === 'http')) {
            throw new UnsafeUrl('Use an https:// URL.');
        }
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrl('Use a plain https://host/path URL, without a user name or password.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (! $allowPrivate && ! in_array($port, [443, 8443], true)) {
            throw new UnsafeUrl('Use port 443 or 8443.');
        }

        if ($allowPrivate) {
            return ['host' => $host, 'port' => $port, 'ip' => null];
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new UnsafeUrl('This host name does not resolve.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new UnsafeUrl('This URL points to a private or reserved address.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
    }
}

<?php

namespace App\Domain\Developers\Webhooks;

/**
 * NguzoPay signatures, outbound (webhooks) and inbound (signed API requests):
 *   header  t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>.<signed payload>")>
 * Receivers recompute v1 and reject timestamps more than five minutes away.
 */
class Signature
{
    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $payload): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }

    public static function header(string $secret, int $timestamp, string $payload): string
    {
        return 't='.$timestamp.',v1='.self::sign($secret, $timestamp, $payload);
    }

    /** @return array{t: ?int, v1: list<string>} */
    public static function parse(string $header): array
    {
        $t = null;
        $v1 = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $t = (int) $v;
            } elseif ($k === 'v1' && preg_match('/^[0-9a-f]{64}$/', $v)) {
                $v1[] = $v;
            }
        }

        return ['t' => $t, 'v1' => $v1];
    }

    public static function verify(string $secret, string $header, string $payload, ?int $now = null): bool
    {
        ['t' => $t, 'v1' => $v1] = self::parse($header);
        $now ??= time();
        if ($t === null || $v1 === [] || abs($now - $t) > self::TOLERANCE_SECONDS) {
            return false;
        }
        $expected = self::sign($secret, $t, $payload);
        foreach ($v1 as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}

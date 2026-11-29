<?php

namespace App\Domain\Collections\Billers;

/**
 * Checks on Azampay Bill Pay calls (Azampay schema, tag "Bill Pay API").
 *
 *  - Authorization: Bearer JWT, HS256 with the shared secret. Claims userId, iat, exp;
 *    the token lives at most 120 s.
 *  - Hash = hex(HMAC-SHA256(secret, SHA-256(minified Data JSON))). The HMAC is over the
 *    raw 32-byte digest, not its hex text: this is the only reading that reproduces both
 *    worked examples in the schema (pinned in AzampayBillPayAuthTest).
 *
 * The Data text is taken from the request exactly as sent and minified, because decoding
 * and re-encoding it can change key order or escaping and break the hash.
 */
class AzampayBillPayAuth
{
    private const MAX_LIFETIME = 120;

    public function __construct(
        private readonly string $secret,
        private readonly string $userId,
        private readonly int $leeway = 30,
    ) {}

    public static function fromConfig(): self
    {
        $config = (array) config('nguzopay.payments.azampay_billpay');

        return new self((string) ($config['secret'] ?? ''), (string) ($config['user_id'] ?? ''), (int) ($config['leeway_seconds'] ?? 30));
    }

    public function configured(): bool
    {
        return $this->secret !== '' && $this->userId !== '';
    }

    /** Null when the token is valid, otherwise why it was refused (for the call log, never for the caller). */
    public function tokenProblem(?string $jwt, ?int $now = null): ?string
    {
        $now ??= time();
        $parts = explode('.', (string) $jwt);
        if (count($parts) !== 3) {
            return 'malformed token';
        }

        [$head, $body, $signature] = $parts;
        $header = json_decode((string) self::base64UrlDecode($head), true);
        $claims = json_decode((string) self::base64UrlDecode($body), true);
        if (! is_array($header) || ! is_array($claims)) {
            return 'malformed token';
        }
        if (($header['alg'] ?? null) !== 'HS256') {
            return 'wrong algorithm';
        }

        $expected = self::base64UrlEncode(hash_hmac('sha256', "{$head}.{$body}", $this->secret, true));
        if (! hash_equals($expected, $signature)) {
            return 'bad signature';
        }

        if (! hash_equals($this->userId, (string) ($claims['userId'] ?? ''))) {
            return 'wrong userId';
        }

        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (! is_numeric($iat) || ! is_numeric($exp)) {
            return 'missing iat or exp';
        }
        [$iat, $exp] = [(int) $iat, (int) $exp];

        if ($exp < $now - $this->leeway) {
            return 'expired';
        }
        if ($iat > $now + $this->leeway) {
            return 'issued in the future';
        }
        if ($exp - $iat > self::MAX_LIFETIME + $this->leeway || $now - $iat > self::MAX_LIFETIME + $this->leeway) {
            return 'older than 120 seconds';
        }

        return null;
    }

    /** True when $hash matches the body's Data member. */
    public function hashMatches(string $rawBody, mixed $hash): bool
    {
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        $given = strtolower(trim($hash));
        foreach ($this->dataCandidates($rawBody) as $data) {
            if (hash_equals($this->hash($data), $given)) {
                return true;
            }
        }

        return false;
    }

    public function hash(string $minifiedData): string
    {
        return hash_hmac('sha256', hash('sha256', $minifiedData, true), $this->secret);
    }

    /**
     * The Data text as sent (minified) first; then re-encodings of the decoded value,
     * in case Azampay hashes its own serialisation rather than the bytes on the wire.
     *
     * @return list<string>
     */
    private function dataCandidates(string $rawBody): array
    {
        $candidates = [];
        if (($raw = self::rawMember($rawBody, 'Data')) !== null) {
            $candidates[] = self::minify($raw);
        }

        $decoded = json_decode($rawBody, true);
        if (is_array($decoded) && array_key_exists('Data', $decoded)) {
            $candidates[] = json_encode($decoded['Data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $candidates[] = json_encode($decoded['Data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $candidates[] = json_encode($decoded['Data']);
        }

        return array_values(array_unique(array_filter($candidates, 'is_string')));
    }

    /** The raw JSON text of a top-level object member, or null. */
    public static function rawMember(string $json, string $key): ?string
    {
        $len = strlen($json);
        $i = self::skipSpace($json, 0);
        if ($i >= $len || $json[$i] !== '{') {
            return null;
        }
        $i++;

        while (true) {
            $i = self::skipSpace($json, $i);
            if ($i >= $len || $json[$i] === '}') {
                return null;
            }
            if ($json[$i] !== '"') {
                return null;
            }
            $keyEnd = self::stringEnd($json, $i);
            if ($keyEnd === null) {
                return null;
            }
            $name = json_decode(substr($json, $i, $keyEnd - $i + 1));
            $i = self::skipSpace($json, $keyEnd + 1);
            if ($i >= $len || $json[$i] !== ':') {
                return null;
            }
            $start = self::skipSpace($json, $i + 1);
            $end = self::valueEnd($json, $start);
            if ($end === null) {
                return null;
            }
            if ($name === $key) {
                return substr($json, $start, $end - $start);
            }
            $i = self::skipSpace($json, $end);
            if ($i < $len && $json[$i] === ',') {
                $i++;
            }
        }
    }

    /** Removes whitespace outside strings. */
    public static function minify(string $json): string
    {
        $out = '';
        $inString = false;
        $len = strlen($json);
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];
            if ($inString) {
                $out .= $c;
                if ($c === '\\' && $i + 1 < $len) {
                    $out .= $json[++$i];
                } elseif ($c === '"') {
                    $inString = false;
                }
            } elseif ($c === '"') {
                $inString = true;
                $out .= $c;
            } elseif (! ctype_space($c)) {
                $out .= $c;
            }
        }

        return $out;
    }

    private static function skipSpace(string $s, int $i): int
    {
        $len = strlen($s);
        while ($i < $len && ctype_space($s[$i])) {
            $i++;
        }

        return $i;
    }

    /** Index of the closing quote of the string starting at $i. */
    private static function stringEnd(string $s, int $i): ?int
    {
        $len = strlen($s);
        for ($j = $i + 1; $j < $len; $j++) {
            if ($s[$j] === '\\') {
                $j++;
            } elseif ($s[$j] === '"') {
                return $j;
            }
        }

        return null;
    }

    /** Index just past the JSON value starting at $i. */
    private static function valueEnd(string $s, int $i): ?int
    {
        $len = strlen($s);
        if ($i >= $len) {
            return null;
        }
        if ($s[$i] === '"') {
            $end = self::stringEnd($s, $i);

            return $end === null ? null : $end + 1;
        }
        if ($s[$i] === '{' || $s[$i] === '[') {
            $depth = 0;
            for ($j = $i; $j < $len; $j++) {
                $c = $s[$j];
                if ($c === '"') {
                    $j = self::stringEnd($s, $j);
                    if ($j === null) {
                        return null;
                    }
                } elseif ($c === '{' || $c === '[') {
                    $depth++;
                } elseif ($c === '}' || $c === ']') {
                    if (--$depth === 0) {
                        return $j + 1;
                    }
                }
            }

            return null;
        }
        // number, true, false, null
        $j = $i;
        while ($j < $len && ! in_array($s[$j], [',', '}', ']'], true) && ! ctype_space($s[$j])) {
            $j++;
        }

        return $j > $i ? $j : null;
    }

    private static function base64UrlDecode(string $value): string|false
    {
        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

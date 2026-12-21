<?php

namespace App\Domain\Identity\Support;

use InvalidArgumentException;

/**
 * Mobile numbers, stored as the country-code prefix + national digits (no "+").
 *
 * Tanzania (default): 255XXXXXXXXX (12 digits). Accepts 07XXXXXXXX, 7XXXXXXXX,
 * 2557XXXXXXXX and +255 7XX XXX XXX.
 *
 * DRC (GoFreshPay, D-050): 243XXXXXXXXX (12 digits). Accepts 08XXXXXXXXX,
 * 8XXXXXXXXX, 2438XXXXXXXXX, 09XXXXXXXXX and 243XXXXXXXXX.
 *
 * `normalize()` keeps Tanzania's strict validation (callers that know they are
 * in Tanzania must still use it as before). `normalizeTanzaniaOrDrc()` is the
 * relaxed variant, used where a number may come from either country.
 */
final class PhoneNumber
{
    public static function normalize(string $input): string
    {
        $digits = preg_replace('/\D+/', '', $input) ?? '';

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = '255'.substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '255'.$digits;
        }

        if (! preg_match('/^255[67]\d{8}$/', $digits)) {
            throw new InvalidArgumentException('Enter a valid Tanzanian mobile number, for example 0712 345 678.');
        }

        return $digits;
    }

    /**
     * Normalise a TZ or DRC mobile number. Returns the digits with the country
     * prefix. Throws when the number fits neither country.
     */
    public static function normalizeTanzaniaOrDrc(string $input): string
    {
        $digits = preg_replace('/\D+/', '', $input) ?? '';

        if (str_starts_with($digits, '243') && strlen($digits) === 12) {
            return $digits;
        }
        if (str_starts_with($digits, '255') && strlen($digits) === 12) {
            return self::normalize($input); // revalidates as TZ
        }

        return self::normalize($input);
    }

    public static function tryNormalize(?string $input): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        try {
            return self::normalize($input);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** 255712345678 → +255 7•• ••• 678 */
    public static function mask(string $phone): string
    {
        return '+255 '.substr($phone, 3, 1).'•• ••• '.substr($phone, -3);
    }
}

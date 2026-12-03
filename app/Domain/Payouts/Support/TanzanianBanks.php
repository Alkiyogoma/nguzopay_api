<?php

namespace App\Domain\Payouts\Support;

/**
 * Banks a payout can go to, keyed by Snippe's bank code (Snippe docs 2026-01-25,
 * "Bank Transfer Disbursements"). The portal offers these names; older payouts
 * have free-text bank names, which codeFor() still recognises.
 */
final class TanzanianBanks
{
    public const ALL = [
        'ABSA' => 'ABSA Bank Tanzania',
        'ACCESS' => 'Access Bank Tanzania',
        'AKIBA' => 'Akiba Commercial Bank',
        'AMANA' => 'Amana Bank',
        'AZANIA' => 'Azania Bank',
        'BANCABC' => 'African Banking Corporation (BancABC)',
        'BARODA' => 'Bank of Baroda Tanzania',
        'BOA' => 'Bank of Africa Tanzania',
        'BOI' => 'Bank of India Tanzania',
        'CANARA' => 'Canara Bank Tanzania',
        'CITI' => 'Citibank Tanzania',
        'CRDB' => 'CRDB Bank',
        'DASHENG' => 'China Dasheng Bank',
        'DCB' => 'DCB Commercial Bank',
        'DTB' => 'Diamond Trust Bank Tanzania',
        'ECOBANK' => 'Ecobank Tanzania',
        'EQUITY' => 'Equity Bank Tanzania',
        'EXIM' => 'Exim Bank Tanzania',
        'FNB' => 'First National Bank Tanzania',
        'GT BANK' => 'Guaranty Trust Bank Tanzania',
        'HABIB' => 'Habib African Bank',
        'ICB' => 'International Commercial Bank Tanzania',
        'IMBANK' => 'I&M Bank Tanzania',
        'KCB' => 'KCB Bank Tanzania',
        'KILIMANJARO' => 'Kilimanjaro Co-operative Bank',
        'MAENDELEO' => 'Maendeleo Bank',
        'MKOMBOZI' => 'Mkombozi Commercial Bank',
        'MWALIMU' => 'Mwalimu Commercial Bank',
        'MWANGA' => 'Mwanga Hakika Microfinance Bank',
        'NBC' => 'NBC Bank',
        'NCBA' => 'NCBA Bank Tanzania',
        'NMB' => 'NMB Bank',
        'PBZ' => "People's Bank of Zanzibar",
        'SCB' => 'Standard Chartered Bank Tanzania',
        'SELCOMPESA' => 'Selcom Pesa Bank',
        'STANBIC' => 'Stanbic Bank Tanzania',
        'TCB' => 'Tanzania Commercial Bank',
        'UBA' => 'United Bank for Africa Tanzania',
        'UCHUMI' => 'Uchumi Commercial Bank',
        'YETU' => 'Yetu Microfinance Bank',
    ];

    /** Other names people type for the same bank, already normalised. */
    private const ALIASES = [
        'NATIONAL' => 'NMB', // National Microfinance Bank
        'NATIONAL OF COMMERCE' => 'NBC',
        'STANDARD CHARTERED' => 'SCB',
        'DIAMOND TRUST' => 'DTB',
        'GUARANTY TRUST' => 'GT BANK',
        'GTBANK' => 'GT BANK',
        'I&M' => 'IMBANK',
        'IM' => 'IMBANK',
        'PEOPLES OF ZANZIBAR' => 'PBZ',
        'DAR ES SALAAM COMMUNITY' => 'DCB',
        'AFRICAN BANKING CORPORATION' => 'BANCABC',
        'POSTAL' => 'TCB',
        'TPB' => 'TCB',
    ];

    /** Snippe's code for a bank name or code, or null when it is not a bank we know. */
    public static function codeFor(?string $bank): ?string
    {
        $raw = strtoupper(trim((string) $bank));
        foreach (self::ALL as $code => $name) {
            if ($raw === $code || $raw === strtoupper($name)) {
                return $code;
            }
        }

        $wanted = self::normalise($raw);
        if ($wanted === '') {
            return null;
        }

        foreach (self::ALL as $code => $name) {
            if ($wanted === self::normalise($code) || $wanted === self::normalise($name)) {
                return $code;
            }
        }

        return self::ALIASES[$wanted] ?? null;
    }

    /** @return list<array{code: string, name: string}> */
    public static function options(): array
    {
        return array_map(fn ($code, $name) => ['code' => $code, 'name' => $name], array_keys(self::ALL), self::ALL);
    }

    /** "CRDB Bank PLC" → "CRDB"; "Bank of Africa (T) Ltd" → "OF AFRICA". */
    private static function normalise(string $name): string
    {
        $s = strtoupper(str_replace(["'", '’', '.'], '', $name));
        $s = preg_replace('/\((T|TZ|TANZANIA)\)|\b(BANK|BANKS|LTD|LIMITED|PLC|TANZANIA|COMMERCIAL|CO-OPERATIVE|COOPERATIVE|MICROFINANCE|THE)\b/', ' ', $s);
        $s = preg_replace('/[^A-Z0-9&]+/', ' ', (string) $s);

        return trim(preg_replace('/\s+/', ' ', (string) $s));
    }
}

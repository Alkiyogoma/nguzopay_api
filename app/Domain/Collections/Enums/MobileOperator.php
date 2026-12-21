<?php

namespace App\Domain\Collections\Enums;

enum MobileOperator: string
{
    case Mpesa = 'mpesa';
    case Airtel = 'airtel';
    case Tigo = 'tigo';         // Mixx by Yas
    case Halopesa = 'halopesa';
    case Azampesa = 'azampesa';
    // DRC operators (GoFreshPay / Moko Afrika, D-050).
    case Orange = 'orange';
    case Afrimoney = 'afrimoney';

    public function label(): string
    {
        return match ($this) {
            self::Mpesa => 'M-Pesa',
            self::Airtel => 'Airtel Money',
            self::Tigo => 'Mixx by Yas',
            self::Halopesa => 'HaloPesa',
            self::Azampesa => 'AzamPesa',
            self::Orange => 'Orange Money',
            self::Afrimoney => 'Afrimoney',
        };
    }

    /**
     * Network from a normalised 255XXXXXXXXX number, by TCRA prefix.
     * Table 9 §4, TCRA National Numbering Plan v1.16 (June 2026):
     *   Vodacom (M-Pesa):   072, 074, 075, 076, 079
     *   Airtel (Airtel):    066, 068, 069, 078
     *   Yas / ex-Tigo:      065, 067, 070, 071, 077
     *   Halotel (Halopesa): 061, 062, 063
     *   TTCL (no MM brand): 073            → returns null
     *   Telxer (064):       not operational → returns null
     * Ported numbers keep their old prefix, so the payer can always override.
     */
    public static function fromPhone(string $msisdn): ?self
    {
        $prefix = substr($msisdn, 3, 2);

        return match ($prefix) {
            '72', '74', '75', '76', '79' => self::Mpesa,
            '66', '68', '69', '78' => self::Airtel,
            '65', '67', '70', '71', '77' => self::Tigo,
            '61', '62', '63' => self::Halopesa,
            default => null, // 073 TTCL, 064 Telxer (not operational), or unknown
        };
    }

    /**
     * Network from a normalised 243XXXXXXXXX DRC number, by ITU prefix.
     * ITU numbering plan (historical / regulatory) with the modern assignee
     * after the rebrandings and M&A that have reshaped DRC telecoms:
     *   Vodacom DRC (M-Pesa):      81, 82           (ITU "Vodacom Congo RDC")
     *   Airtel DRC (Airtel Money): 97, 98, 99       (ITU "Celtel Congo" → Zain → Airtel)
     *   Orange DRC (Orange Money): 80, 85, 89       (ITU "Supercell" → Tigo DRC → Orange, and "Sait-Télécom")
     *   Africell DRC (Afrimoney):  84, 90           (ITU "CCT" → Africell)
     *   Yozma Timeturns 88 → defunct/unclear, so null.
     * A hint only: GoFreshPay (D-050) still asks the payer to pick `method`
     * explicitly, because live routing shifts with licence changes and ports.
     */
    public static function fromDrcPhone(string $msisdn): ?self
    {
        $prefix = substr($msisdn, 3, 2);

        return match ($prefix) {
            '81', '82' => self::Mpesa,
            '97', '98', '99' => self::Airtel,
            '80', '85', '89' => self::Orange,
            '84', '90' => self::Afrimoney,
            default => null, // 88 Yozma, 83 and others unassigned or uncertain
        };
    }

    /** Free-text operator names from providers ("Mpesa", "Tigo", "airtel", "vodacom"). */
    public static function tryFromProvider(?string $name): ?self
    {
        $name = strtolower(preg_replace('/[^a-z]/i', '', (string) $name));

        return match (true) {
            in_array($name, ['mpesa', 'vodacom', 'mpesatz'], true) => self::Mpesa,
            str_starts_with($name, 'airtel') => self::Airtel,
            in_array($name, ['tigo', 'tigopesa', 'mixx', 'mixxbyyas', 'yas'], true) => self::Tigo,
            str_starts_with($name, 'halo') => self::Halopesa,
            str_starts_with($name, 'azam') => self::Azampesa,
            str_starts_with($name, 'orange') => self::Orange,
            in_array($name, ['afrimoney', 'africell', 'afri'], true) => self::Afrimoney,
            default => null,
        };
    }
}

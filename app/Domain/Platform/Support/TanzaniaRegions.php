<?php

namespace App\Domain\Platform\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/** Tanzania's 31 administrative regions (26 mainland, 5 Zanzibar). One list for forms, validation and reports. */
final class TanzaniaRegions
{
    public const ALL = [
        'Arusha', 'Dar es Salaam', 'Dodoma', 'Geita', 'Iringa', 'Kagera', 'Katavi', 'Kigoma',
        'Kilimanjaro', 'Lindi', 'Manyara', 'Mara', 'Mbeya', 'Morogoro', 'Mtwara', 'Mwanza',
        'Njombe', 'Pemba North', 'Pemba South', 'Pwani', 'Rukwa', 'Ruvuma', 'Shinyanga',
        'Simiyu', 'Singida', 'Songwe', 'Tabora', 'Tanga', 'Unguja North', 'Unguja South',
        'Unguja Urban West',
    ];

    public static function rule(): In
    {
        return Rule::in(self::ALL);
    }
}

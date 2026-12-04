<?php

namespace App\Support;

/** الفلوس بتتحسب بالقروش (أرقام صحيحة) عشان نتجنب أخطاء الكسور العشرية */
class Money
{
    public static function cents(string|int|float|null $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    public static function fmt(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}

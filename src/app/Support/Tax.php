<?php

namespace App\Support;

/**
 * ضريبة القيمة المضافة: الأسعار شاملة الضريبة دايماً، فالضريبة جزء من الإجمالي
 * (الإجمالي × النسبة ÷ (100 + النسبة)) ومابتغيّرش اللي العميل بيدفعه.
 */
class Tax
{
    public static function extract(int $totalCents, ?float $rate): int
    {
        if (! $rate || $rate <= 0 || $totalCents <= 0) {
            return 0;
        }

        return (int) round($totalCents * $rate / (100 + $rate));
    }
}

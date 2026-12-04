<?php

namespace App\Support;

/**
 * باركود EAN-13 داخلي: بيبدأ بـ 2 (النطاق المخصص للاستخدام الداخلي في المحلات)
 * + رقم تسلسلي من 11 خانة + خانة تحقق. مناسب للطباعة والمسح بأي قارئ باركود.
 */
class Barcode
{
    public static function ean13(int $sequence): string
    {
        $base = '2' . str_pad((string) $sequence, 11, '0', STR_PAD_LEFT);

        return $base . self::checkDigit($base);
    }

    public static function checkDigit(string $digits12): int
    {
        $sum = 0;
        foreach (str_split($digits12) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - ($sum % 10)) % 10;
    }

    public static function isValidEan13(string $code): bool
    {
        return strlen($code) === 13
            && ctype_digit($code)
            && (int) $code[12] === self::checkDigit(substr($code, 0, 12));
    }
}

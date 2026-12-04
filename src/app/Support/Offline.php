<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * سياق العملية اللي جاية من مزامنة الأوفلاين (هيدر X-Offline-Op).
 * - at(): وقت العملية الحقيقي على الجهاز (عشان الفاتورة تتحسب على يومها الصح)، محصور بين آخر 90 يوم ودلوقتي.
 * - البيع الأوفلاين بيعدّي حتى لو الرصيد هيبقى بالسالب (القطعة اتباعت فعلاً) وبيتعلّم في السجل.
 */
class Offline
{
    public static function active(): bool
    {
        return (bool) request()?->header('X-Offline-Op');
    }

    public static function at(): ?Carbon
    {
        if (! self::active()) {
            return null;
        }
        $raw = request()->header('X-Offline-At');
        if (! $raw) {
            return null;
        }
        try {
            $t = Carbon::parse($raw)->utc();
        } catch (\Throwable) {
            return null;
        }
        $now = now();

        return $t->greaterThan($now) ? $now : ($t->lessThan($now->copy()->subDays(90)) ? $now->copy()->subDays(90) : $t);
    }

    /** البيع الأوفلاين يعدّي حتى لو الرصيد هيبقى بالسالب؟ (اختياري من الإعدادات، مقفول افتراضياً) */
    public static function allowNegative(): bool
    {
        if (! self::active()) {
            return false;
        }
        $raw = \Illuminate\Support\Facades\DB::table('tenants')->where('id', app(CurrentTenant::class)->id())->value('settings');
        $s = is_string($raw) ? json_decode($raw, true) : (array) $raw;

        return (bool) ($s['offline_allow_negative'] ?? false);
    }

    public static function ref(): ?string
    {
        $r = (string) request()?->header('X-Offline-Ref');

        return self::active() && preg_match('/^OFF-[0-9A-Z\-]{1,16}$/', $r) ? $r : null;
    }
}

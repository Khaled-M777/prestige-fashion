<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Http\Request;

/**
 * قفل الإعدادات: لو المالك حط كلمة سر، أي تعديل في الإعدادات محتاج "تصريح" مؤقت
 * بيتاخد بكلمة السر دي (حتى لو اللي فاتح هو حساب المالك نفسه على جهاز الكاشير).
 * التصريح: "انتهاء.توقيع" مربوط بالمحل والمستخدم، وبيتبعت في هيدر X-Settings-Unlock.
 */
class SettingsLock
{
    public const HEADER = 'X-Settings-Unlock';
    public const TTL_MINUTES = 60;

    public static function enabled(Tenant $tenant): bool
    {
        return ! empty($tenant->getAttribute('settings_pin'));
    }

    public static function issue(int $tenantId, int $userId): array
    {
        $exp = now()->addMinutes(self::TTL_MINUTES)->getTimestamp();

        return ['token' => $exp . '.' . self::sign($tenantId, $userId, $exp), 'expires_at' => $exp, 'expires_in' => self::TTL_MINUTES * 60];
    }

    public static function valid(Request $request, int $tenantId): bool
    {
        $raw = (string) $request->header(self::HEADER, '');
        if (! preg_match('/^(\d{9,12})\.([a-f0-9]{64})$/', $raw, $m)) {
            return false;
        }
        $exp = (int) $m[1];
        $user = $request->user();

        return $user && $exp > now()->getTimestamp() && hash_equals(self::sign($tenantId, $user->id, $exp), $m[2]);
    }

    private static function sign(int $tenantId, int $userId, int $exp): string
    {
        return hash_hmac('sha256', "settings-unlock|$tenantId|$userId|$exp", (string) config('app.key'));
    }
}

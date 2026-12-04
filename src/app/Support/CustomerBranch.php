<?php

namespace App\Support;

use App\Models\User;
use App\Services\SalesService;
use Illuminate\Database\Eloquent\Builder;

/**
 * عملاء منفصلين لكل فرع (إعداد customers_per_branch).
 * مقفول: كل العملاء مشتركين زي الأول. مفتوح: كل فرع بيشوف عملاؤه بس (+ العملاء المشتركين القدام).
 */
class CustomerBranch
{
    public static function enabled(): bool
    {
        // من الداتابيز مباشرة (الإعداد ممكن يكون اتغيّر في نفس الجلسة)
        $raw = \Illuminate\Support\Facades\DB::table('tenants')->where('id', app(CurrentTenant::class)->id())->value('settings');
        $settings = is_string($raw) ? json_decode($raw, true) : (array) $raw;

        return (bool) (($settings['customers_per_branch'] ?? false) || ($settings['branch_isolation'] ?? false));
    }

    /** الفرع اللي العميل الجديد بيتسجّل عليه (null = مشترك) */
    public static function branchFor(User $user): ?int
    {
        return self::enabled() ? app(SalesService::class)->activeBranchId($user) ?? $user->branches()->value('branches.id') : null;
    }

    public static function attrs(User $user): array
    {
        $b = self::branchFor($user);

        return ['branch_id' => $b, 'branch_scope' => $b ?? 0];
    }

    /** فلترة العملاء على فرع المستخدم الحالي */
    public static function scope(Builder $query, User $user): Builder
    {
        if (! self::enabled()) {
            return $query;
        }
        $b = app(SalesService::class)->activeBranchId($user);
        if ($b) {
            return $query->whereIn('customers.branch_scope', [0, $b]);
        }
        if ($user->is_owner) {
            return $query; // المالك من غير فرع محدد بيشوف الكل
        }

        return $query->whereIn('customers.branch_scope', array_merge([0], $user->branches()->pluck('branches.id')->all()));
    }

    /** نطاق التكرار: نفس الرقم مينفعش يتكرر في نفس الفرع (أو في الكل لو مشترك) */
    public static function scopeKey(User $user): int
    {
        return self::branchFor($user) ?? 0;
    }
}

<?php

namespace App\Support;

use App\Models\Tenant;

/**
 * مزايا السيستم اللي إدارة المنصة بتفتحها أو تقفلها لكل محل (على حسب الباقة أو الاتفاق).
 * الميزة المقفولة بتقفل الصلاحيات بتاعتها من السيرفر (حتى للأونر)، فالشاشة بتختفي
 * والـ API بيرفض، حتى لو حد وصل للرابط مباشرة.
 * المتخزن على المحل هو المزايا المقفولة بس، فأي ميزة جديدة بتبقى مفتوحة للمحلات القديمة.
 */
class Features
{
    /** المفتاح => [الاسم، الوصف، الصلاحيات اللي بتتقفل معاها] */
    public const CATALOG = [
        'online'     => ['الموقع وطلبات الأونلاين', 'ربط الموقع واستلام طلباته ومزامنة المنتجات (لو المحل مالوش موقع اقفلها)', ['online_orders.*']],
        'promotions' => ['العروض والكوبونات', 'خصومات تلقائية وأكواد خصم في الكاشير والموقع', ['promotions.*']],
        'customers'  => ['العملاء والآجل', 'حسابات العملاء والبيع بالآجل والتحصيل', ['customers.*']],
        'suppliers'  => ['الموردين', 'حسابات الموردين والمرتجعات والدفعات', ['suppliers.*']],
        'expenses'   => ['المصروفات', 'تسجيل المصروفات وتصنيفها', ['expenses.*']],
        'reports'    => ['التقارير ولوحة المالك', 'المبيعات والأرباح والمخزون والضرايب', ['reports.view', 'reports.financial']],
        'exports'    => ['التصدير لـ Excel', 'تنزيل التقارير والبيانات', ['reports.export']],
        'multi_branch' => ['فروع متعددة', 'أكتر من فرع، والتحويلات بينهم. من غيرها المحل فرع واحد', ['inventory.transfer', 'sales.view_all_branches']],
        'warehouses' => ['المخازن', 'مخازن منفصلة عن الفروع (بتختفي من كل الشاشات لو مقفولة)', ['warehouses.*']],
        'transfers'  => ['التحويلات', 'نقل البضاعة بين الفروع والمخازن', ['inventory.transfer']],
        'stocktake'  => ['الجرد', 'جرد المخزون وتسوية الفروق', ['inventory.count']],
        'labels'     => ['طباعة الباركود', 'ملصقات الباركود للمنتجات', ['products.print_labels']],
        'import'     => ['استيراد المنتجات', 'رفع المنتجات من ملف Excel', ['products.import']],
        'roles'      => ['الأدوار المخصصة', 'إنشاء أدوار وصلاحيات خاصة بالمحل', ['roles.manage']],
        'audit'      => ['سجل العمليات', 'مين عمل إيه وإمتى', ['audit.view']],
    ];

    /** باقات جاهزة (إدارة المنصة تقدر تعدّل بعدها ميزة ميزة) */
    public const PLANS = [
        'basic'    => ['أساسية (فرع واحد)', ['labels', 'customers', 'expenses', 'reports']],
        'standard' => ['متوسطة', ['labels', 'customers', 'expenses', 'reports', 'suppliers', 'promotions', 'multi_branch', 'transfers', 'stocktake', 'exports', 'import']],
        'full'     => ['كاملة', null], // null = كل المزايا
    ];

    /** @var array<int, ?array> */
    private static array $cache = [];

    public static function keys(): array
    {
        return array_keys(self::CATALOG);
    }

    /** المزايا المقفولة لمحل */
    public static function disabled(?Tenant $tenant): array
    {
        if (! $tenant) {
            return [];
        }
        $raw = $tenant->getAttribute('disabled_features');
        $list = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);

        return array_values(array_intersect($list, self::keys()));
    }

    public static function enabled(?Tenant $tenant): array
    {
        return array_values(array_diff(self::keys(), self::disabled($tenant)));
    }

    public static function has(?Tenant $tenant, string $feature): bool
    {
        return ! in_array($feature, self::disabled($tenant), true);
    }

    /** للمحل الحالي (في الطلب الحالي) */
    public static function current(string $feature): bool
    {
        return self::has(app(CurrentTenant::class)->get(), $feature);
    }

    /** الصلاحية دي تبع ميزة مقفولة؟ */
    public static function blocksAbility(?Tenant $tenant, string $ability): bool
    {
        foreach (self::disabled($tenant) as $f) {
            foreach (self::CATALOG[$f][2] as $pattern) {
                if ($pattern === $ability || (str_ends_with($pattern, '.*') && str_starts_with($ability, substr($pattern, 0, -1)))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** يشيل من قايمة الصلاحيات أي صلاحية تبع ميزة مقفولة */
    public static function filterPermissions(?Tenant $tenant, array $permissions): array
    {
        return array_values(array_filter($permissions, fn ($p) => ! self::blocksAbility($tenant, $p)));
    }

    /** للواجهة في إدارة المنصة */
    public static function catalog(): array
    {
        return [
            'features' => array_map(fn ($k) => ['key' => $k, 'name' => self::CATALOG[$k][0], 'desc' => self::CATALOG[$k][1]], self::keys()),
            'plans' => array_map(fn ($k) => ['key' => $k, 'name' => self::PLANS[$k][0], 'features' => self::PLANS[$k][1] ?? self::keys()], array_keys(self::PLANS)),
        ];
    }
}

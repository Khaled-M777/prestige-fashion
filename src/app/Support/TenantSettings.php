<?php

namespace App\Support;

use App\Models\Tenant;

/** إعدادات المتجر مع القيم الافتراضية (المخزنة في tenants.settings) */
class TenantSettings
{
    public const DEFAULTS = [
        'allow_negative_stock' => false,
        'offline_allow_negative' => false, // من غير نت: البيع يعدّي حتى لو الرصيد هيبقى بالسالب (ويتعلّم للمراجعة)
        'require_customer' => false,    // لازم يتسجل عميل (اسم + تليفون) على كل فاتورة
        'customers_per_branch' => false, // كل فرع ليه عملاؤه (مايظهروش في الفروع التانية)
        'branch_isolation' => false,     // فصل الفروع بالكامل: منتجات وأقسام وعروض وعملاء وموردين ومصروفات وموظفين لكل فرع
        'employees' => [
            'attendance' => false,      // تسجيل حضور وانصراف الموظفين
            'payroll_expense' => false, // صرف المرتبات/السلف بيتسجّل مصروف تلقائي
        ],
        'low_stock_threshold' => 3,
        'store_phone' => null,
        'store_address' => null,
        'tax_number' => null,
        'tax' => [
            'enabled' => false,
            'rate' => 14,
        ],
        'receipt' => [
            'header' => [],
            'footer' => null,
            'show_barcode' => true,
            'paper_width_mm' => 80,
            'logo' => null,         // صورة (data:image/png;base64,...) بتتطبع أعلى الإيصال
            'logo_width' => 60,     // عرض اللوجو % من عرض الورق
            'show_name' => true,    // اسم المحل تحت اللوجو
            'font_size' => 12,      // حجم الخط العادي
            'title_size' => 16,     // حجم اسم المحل
            'total_size' => 14,     // حجم سطر الإجمالي
            'bold' => false,        // كل الكلام عريض (أوضح على الطابعات الحرارية)
            'print_width' => null,  // عرض منطقة الطباعة بالمم (فاضي = 72 لورق 80 و 48 لورق 58)
            'offset' => 0,          // تحريك الإيصال يمين/شمال بالمم لو الطابعة بتطبع مزاحة
        ],
    ];

    public static function for(?Tenant $tenant): array
    {
        $stored = $tenant?->settings ?? [];
        $merged = array_replace_recursive(self::DEFAULTS, $stored);
        $merged['receipt']['header'] = array_values($stored['receipt']['header'] ?? []);

        return $merged;
    }

    public static function present(Tenant $tenant): array
    {
        return [
            'name' => $tenant->name,
            'currency' => $tenant->currency,
            'timezone' => $tenant->timezone,
            'locale' => $tenant->locale,
            'settings' => self::for($tenant),
        ];
    }
}

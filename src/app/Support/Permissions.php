<?php

namespace App\Support;

use Spatie\Permission\Models\Permission;

/**
 * كتالوج الصلاحيات الكامل للنظام. الصلاحيات ثابتة ومعرّفة هنا،
 * أما الأدوار فكل عميل (tenant) بيعمل أدواره الخاصة ويوزع عليها الصلاحيات دي.
 */
class Permissions
{
    public const GUARD = 'web';

    public const GROUPS = [
        'products'      => ['view', 'create', 'update', 'delete', 'import', 'print_labels'],
        'inventory'     => ['view', 'adjust', 'transfer', 'receive', 'count'],
        'sales'         => ['view', 'create', 'discount', 'price_override', 'void', 'return', 'view_all_branches'],
        'shifts'        => ['open', 'close', 'view'],
        'customers'     => ['view', 'manage', 'collect', 'credit'],
        'suppliers'     => ['view', 'manage', 'pay'],
        'online_orders' => ['view', 'manage'],
        'promotions'    => ['view', 'manage'],
        'expenses'      => ['view', 'manage'],
        'employees'     => ['view', 'manage', 'attendance'],
        'reports'       => ['view', 'financial', 'export'],
        'branches'      => ['view', 'manage'],
        'warehouses'    => ['view', 'manage'],
        'users'         => ['view', 'manage'],
        'roles'         => ['manage'],
        'settings'      => ['manage'],
        'audit'         => ['view'],
    ];

    /** @return string[] كل الصلاحيات بصيغة group.action */
    public static function all(): array
    {
        $all = [];
        foreach (self::GROUPS as $group => $actions) {
            foreach ($actions as $action) {
                $all[] = "$group.$action";
            }
        }

        return $all;
    }

    /** للواجهة: الصلاحيات مجمّعة حسب القسم */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $actions) {
            $out[$group] = array_map(fn ($a) => "$group.$a", $actions);
        }

        return $out;
    }

    /** يتأكد إن كل الصلاحيات موجودة في الداتا بيز (آمن للتكرار) */
    public static function sync(): void
    {
        foreach (self::all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }
    }
}

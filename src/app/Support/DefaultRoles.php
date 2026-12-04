<?php

namespace App\Support;

use App\Models\Tenant;
use Spatie\Permission\Models\Role;

/**
 * الأدوار الجاهزة اللي بتتعمل لكل عميل جديد. الأونر يقدر يعدلها أو يمسحها
 * أو يعمل أدوار تانية من عنده.
 *
 * مهم: أي عميل جديد (تسجيل أو seeder) لازم يناديها: DefaultRoles::createFor($tenant)
 */
class DefaultRoles
{
    public static function definitions(): array
    {
        return [
            'مدير فرع' => [
                'products.view', 'products.print_labels',
                'inventory.view', 'inventory.transfer', 'inventory.receive', 'inventory.count',
                'sales.view', 'sales.create', 'sales.discount', 'sales.price_override', 'sales.void', 'sales.return',
                'shifts.open', 'shifts.close', 'shifts.view',
                'customers.view', 'customers.manage', 'customers.collect', 'customers.credit',
                'online_orders.view', 'online_orders.manage',
                'promotions.view',
                'expenses.view', 'expenses.manage',
                'employees.view', 'employees.attendance',
                'reports.view',
                'branches.view', 'warehouses.view', 'users.view',
            ],
            'كاشير' => [
                'products.view', 'inventory.view',
                'sales.view', 'sales.create',
                'shifts.open', 'shifts.close',
                'customers.view',
            ],
            'أمين مخزن' => [
                'products.view', 'products.create', 'products.update', 'products.print_labels',
                'inventory.view', 'inventory.adjust', 'inventory.transfer', 'inventory.receive', 'inventory.count',
                'suppliers.view', 'suppliers.manage', 'suppliers.pay',
                'branches.view', 'warehouses.view',
            ],
            'محاسب' => [
                'reports.view', 'reports.financial', 'reports.export',
                'expenses.view', 'expenses.manage',
                'employees.view', 'employees.manage',
                'sales.view', 'suppliers.view', 'suppliers.pay', 'customers.view', 'customers.collect', 'inventory.view',
            ],
        ];
    }

    public static function createFor(Tenant $tenant): void
    {
        Permissions::sync();

        app(CurrentTenant::class)->runAs($tenant, function () {
            foreach (self::definitions() as $name => $permissions) {
                $role = Role::findOrCreate($name, Permissions::GUARD);
                $role->syncPermissions($permissions);
            }
        });
    }
}

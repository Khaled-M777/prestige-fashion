<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

// صلاحيات الموظفين الجديدة للأدوار الجاهزة عند العملاء الحاليين
return new class extends Migration
{
    public function up(): void
    {
        Permissions::sync();
        $grant = ['مدير فرع' => ['employees.view', 'employees.attendance'], 'محاسب' => ['employees.view', 'employees.manage']];
        foreach ($grant as $name => $perms) {
            foreach (Role::withoutGlobalScopes()->where('name', $name)->get() as $role) {
                $role->givePermissionTo($perms);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
    }
};

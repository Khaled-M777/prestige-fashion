<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use App\Support\Permissions;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

/**
 * بعد أي تحديث بيضيف صلاحيات جديدة: بيسجلها في الداتا بيز وبيضيف الناقص بس
 * للأدوار الجاهزة الموجودة عند كل عميل (مابيشيلش ولا بيغير أي صلاحية موجودة).
 */
class SyncPermissions extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Register new permissions and add missing ones to the default roles of every tenant';

    public function handle(CurrentTenant $current): int
    {
        Permissions::sync();
        $added = 0;

        foreach (Tenant::all() as $tenant) {
            $current->runAs($tenant, function () use (&$added) {
                foreach (DefaultRoles::definitions() as $name => $permissions) {
                    $role = Role::where('name', $name)->where('guard_name', Permissions::GUARD)->first();
                    if (! $role) {
                        continue;
                    }
                    $missing = array_diff($permissions, $role->permissions->pluck('name')->all());
                    if ($missing) {
                        $role->givePermissionTo($missing);
                        $added += count($missing);
                    }
                }
            });
        }

        $this->info("Permissions synced. Added $added role permission(s).");

        return self::SUCCESS;
    }
}

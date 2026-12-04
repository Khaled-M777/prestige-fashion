<?php

namespace App\Support;

use App\Models\User;

class Delegation
{
    /**
     * أي مستخدم غير الأونر مايقدرش يمنح صلاحيات هو نفسه مايملكهاش
     * (يمنع تصعيد الصلاحيات: مدير فرع يعمل لنفسه دور بكل الصلاحيات).
     *
     * @param string[] $permissionNames
     */
    public static function assertCanGrant(User $actor, array $permissionNames): void
    {
        if ($actor->is_owner) {
            return;
        }

        $held = $actor->getAllPermissions()->pluck('name')->all();

        if (array_diff($permissionNames, $held)) {
            abort(403, 'لا يمكنك منح صلاحيات لا تملكها.');
        }
    }
}

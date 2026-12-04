<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * عدادات متسلسلة لكل عميل، آمنة مع الطلبات المتزامنة (قفل على الصف).
 */
class Counter
{
    public static function next(int $tenantId, string $name): int
    {
        return DB::transaction(function () use ($tenantId, $name) {
            DB::table('counters')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'name' => $name,
                'value' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::table('counters')
                ->where('tenant_id', $tenantId)
                ->where('name', $name)
                ->lockForUpdate()
                ->first();

            $value = $row->value + 1;

            DB::table('counters')->where('id', $row->id)->update([
                'value' => $value,
                'updated_at' => now(),
            ]);

            return $value;
        });
    }
}

<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;

/** تقييد الاستعلامات على المواقع اللي المستخدم له وصول عليها (الأونر يشوف كله) */
class LocationAccess
{
    /** @return array{branch: int[], warehouse: int[]} */
    public static function ids(User $user): array
    {
        return [
            'branch' => $user->branches()->pluck('branches.id')->all(),
            'warehouse' => $user->warehouses()->pluck('warehouses.id')->all(),
        ];
    }

    public static function scope(Builder $query, User $user, string $typeColumn = 'location_type', string $idColumn = 'location_id'): void
    {
        if ($user->is_owner) {
            return;
        }

        $ids = self::ids($user);

        $query->where(function (Builder $w) use ($ids, $typeColumn, $idColumn) {
            $w->where(fn ($b) => $b->where($typeColumn, StockLocation::BRANCH)->whereIn($idColumn, $ids['branch']))
              ->orWhere(fn ($b) => $b->where($typeColumn, StockLocation::WAREHOUSE)->whereIn($idColumn, $ids['warehouse']));
        });
    }

    /** أسماء المواقع (بما فيها المحذوفة) لعرضها في الردود، بتتحمل مرة واحدة لكل طلب */
    public static function names(): array
    {
        return [
            StockLocation::BRANCH => Branch::withTrashed()->pluck('name', 'id')->all(),
            StockLocation::WAREHOUSE => Warehouse::withTrashed()->pluck('name', 'id')->all(),
        ];
    }
}

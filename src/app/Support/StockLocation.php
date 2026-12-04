<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;
use App\Models\Warehouse;

/** موقع مخزون: فرع أو مخزن. بيتحقق إنه تبع العميل الحالي وإن المستخدم له وصول عليه. */
final class StockLocation
{
    public const BRANCH = 'branch';
    public const WAREHOUSE = 'warehouse';

    private function __construct(public readonly string $type, public readonly int $id)
    {
    }

    public static function make(string $type, int|string $id): self
    {
        abort_unless(in_array($type, [self::BRANCH, self::WAREHOUSE], true), 422, 'نوع الموقع غير صحيح.');

        return new self($type, (int) $id);
    }

    /** الموقع لازم يكون موجود ومن نفس العميل (العزل التلقائي بيخلي الموقع بتاع عميل تاني "مش موجود") */
    public function model(): Branch|Warehouse
    {
        $model = $this->type === self::BRANCH ? Branch::find($this->id) : Warehouse::find($this->id);
        abort_unless($model, 422, 'الموقع غير موجود.');

        return $model;
    }

    public function activeModel(): Branch|Warehouse
    {
        $model = $this->model();
        abort_unless($model->is_active, 422, 'الموقع غير نشط.');

        return $model;
    }

    public function same(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    public function canBeUsedBy(User $user): bool
    {
        if ($user->is_owner) {
            return true;
        }

        return $this->type === self::BRANCH
            ? $user->canAccessBranch($this->id)
            : $user->canAccessWarehouse($this->id);
    }

    public function assertAccess(User $user): void
    {
        abort_unless($this->canBeUsedBy($user), 403, 'ليس لديك صلاحية على هذا الموقع.');
    }
}

<?php

namespace App\Services;

use App\Models\StockMovement;
use App\Support\CurrentTenant;
use App\Support\InsufficientStockException;
use App\Support\StockLocation;
use Illuminate\Support\Facades\DB;

/**
 * المكان الوحيد اللي بيغيّر أرصدة المخزون. كل تغيير:
 *  - بيتم داخل transaction مع قفل على صف الرصيد (مفيش حالتين بيبيعوا نفس القطعة مع بعض)
 *  - بيتسجل في سجل الحركات اللي مابيتعدلش
 *  - بيرفض الرصيد السالب إلا لو اتطلب صراحة (للمبيعات حسب إعداد العميل لاحقاً)
 */
class StockService
{
    public function change(
        StockLocation $location,
        int $variantId,
        int $delta,
        string $type,
        ?int $userId = null,
        ?string $note = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        bool $allowNegative = false,
    ): StockMovement {
        return DB::transaction(function () use ($location, $variantId, $delta, $type, $userId, $note, $referenceType, $referenceId, $allowNegative) {
            $row = $this->lockLevel($location, $variantId);

            return $this->apply($row, $location, $variantId, $row->quantity + $delta, $delta, $type, $userId, $note, $referenceType, $referenceId, $allowNegative);
        });
    }

    /** يضبط الرصيد على رقم محدد (جرد/تسوية). بيرجع null لو الرصيد هو هو. */
    public function setQuantity(
        StockLocation $location,
        int $variantId,
        int $target,
        string $type,
        ?int $userId = null,
        ?string $note = null,
    ): ?StockMovement {
        return DB::transaction(function () use ($location, $variantId, $target, $type, $userId, $note) {
            $row = $this->lockLevel($location, $variantId);
            $delta = $target - $row->quantity;

            if ($delta === 0) {
                return null;
            }

            return $this->apply($row, $location, $variantId, $target, $delta, $type, $userId, $note, null, null, false);
        });
    }

    public function quantity(StockLocation $location, int $variantId): int
    {
        return (int) DB::table('stock_levels')
            ->where('tenant_id', $this->tenantId())
            ->where('location_type', $location->type)
            ->where('location_id', $location->id)
            ->where('variant_id', $variantId)
            ->value('quantity');
    }

    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id() ?? throw new \LogicException('No current tenant for stock operation.');
    }

    private function lockLevel(StockLocation $location, int $variantId): object
    {
        $tenantId = $this->tenantId();

        DB::table('stock_levels')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'variant_id' => $variantId,
            'location_type' => $location->type,
            'location_id' => $location->id,
            'quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('variant_id', $variantId)
            ->where('location_type', $location->type)
            ->where('location_id', $location->id)
            ->lockForUpdate()
            ->first();
    }

    private function apply(object $row, StockLocation $location, int $variantId, int $newQuantity, int $delta, string $type, ?int $userId, ?string $note, ?string $referenceType, ?int $referenceId, bool $allowNegative): StockMovement
    {
        if (! $allowNegative && $newQuantity < 0) {
            throw new InsufficientStockException($variantId, (int) $row->quantity, abs($delta));
        }

        DB::table('stock_levels')->where('id', $row->id)->update([
            'quantity' => $newQuantity,
            'updated_at' => now(),
        ]);

        return StockMovement::create([
            'variant_id' => $variantId,
            'location_type' => $location->type,
            'location_id' => $location->id,
            'type' => $type,
            'quantity_change' => $delta,
            'quantity_after' => $newQuantity,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'user_id' => $userId,
            'note' => $note,
        ]);
    }
}

<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** حمايات الحذف: ما نمسحش حاجة عليها رصيد أو عمليات شغالة */
class LocationGuard
{
    /** فرع/مخزن: ممنوع حذفه لو عليه رصيد أو تحويل في الطريق أو وردية مفتوحة */
    public static function assertLocationDeletable(string $type, int $id): void
    {
        $tenantId = app(CurrentTenant::class)->id();

        $hasStock = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)->where('location_type', $type)->where('location_id', $id)
            ->where('quantity', '<>', 0)->exists();
        abort_if($hasStock, 422, 'لا يمكن الحذف: عليه رصيد مخزون. انقل الرصيد أولاً أو اجعله غير نشط.');

        $inTransit = DB::table('stock_transfers')
            ->where('tenant_id', $tenantId)->where('status', 'in_transit')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('from_type', $type)->where('from_id', $id))
                ->orWhere(fn ($w) => $w->where('to_type', $type)->where('to_id', $id)))
            ->exists();
        abort_if($inTransit, 422, 'لا يمكن الحذف: فيه تحويلات في الطريق مرتبطة به.');

        if ($type === StockLocation::BRANCH) {
            $openShift = DB::table('shifts')
                ->where('tenant_id', $tenantId)->where('branch_id', $id)->where('status', 'open')->exists();
            abort_if($openShift, 422, 'لا يمكن الحذف: فيه وردية مفتوحة في هذا الفرع.');
        }
    }

    /** أصناف: ممنوع حذفها لو ليها رصيد أو داخلة في تحويل في الطريق */
    public static function assertVariantsDeletable(array $variantIds): void
    {
        if (! $variantIds) {
            return;
        }

        $tenantId = app(CurrentTenant::class)->id();

        $hasStock = DB::table('stock_levels')
            ->where('tenant_id', $tenantId)->whereIn('variant_id', $variantIds)->where('quantity', '<>', 0)->exists();
        abort_if($hasStock, 422, 'لا يمكن الحذف: الصنف له رصيد في المخزون. صفّر الرصيد أولاً أو اجعله غير نشط.');

        $inTransit = DB::table('stock_transfer_items')
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_items.transfer_id')
            ->where('stock_transfers.tenant_id', $tenantId)->where('stock_transfers.status', 'in_transit')
            ->whereIn('stock_transfer_items.variant_id', $variantIds)->exists();
        abort_if($inTransit, 422, 'لا يمكن الحذف: الصنف داخل تحويل في الطريق.');
    }
}

<?php

namespace App\Services;

use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\StockLocation;
use Illuminate\Support\Facades\DB;

/**
 * دورة التحويل: إنشاء (بيخصم من المصدر فوراً ويبقى "في الطريق") ثم استلام من الوجهة
 * (بيزيد رصيد الوجهة) أو إلغاء (بيرجع الكمية للمصدر).
 */
class TransferService
{
    public function __construct(private StockService $stock)
    {
    }

    /** @param array<int,array{variant_id:int,quantity:int}> $items */
    public function create(User $user, StockLocation $from, StockLocation $to, array $items, ?string $note): StockTransfer
    {
        $tenantId = app(CurrentTenant::class)->id();

        // فصل الفروع: مينفعش تحويل منتج تبع فرع لفرع تاني (المشترك والمخازن عادي)
        $ctx = \App\Support\BranchContext::get();
        if ($ctx->enabled() && $to->type === StockLocation::BRANCH) {
            $bad = \App\Models\ProductVariant::with('product')->whereIn('id', array_column($items, 'variant_id'))->get()
                ->first(fn ($v) => ! $ctx->allows((int) $v->product?->branch_scope, $to->id));
            abort_if($bad, 422, 'المنتج ' . ($bad?->product?->name ?? '') . ' تبع فرع تاني، مينفعش يتحوّل للفرع ده.');
        }

        return DB::transaction(function () use ($user, $from, $to, $items, $note, $tenantId) {
            $transfer = StockTransfer::create([
                'number' => 'TR-' . str_pad((string) Counter::next($tenantId, 'transfer'), 6, '0', STR_PAD_LEFT),
                'from_type' => $from->type,
                'from_id' => $from->id,
                'to_type' => $to->type,
                'to_id' => $to->id,
                'status' => 'in_transit',
                'created_by' => $user->id,
                'note' => $note,
                'sent_at' => now(),
            ]);

            // ترتيب ثابت للقفل عشان نتجنب deadlock بين عمليتين متزامنتين
            usort($items, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);

            foreach ($items as $item) {
                $transfer->items()->create(['variant_id' => $item['variant_id'], 'quantity' => $item['quantity']]);

                $this->stock->change(
                    $from, $item['variant_id'], -$item['quantity'], 'transfer_out',
                    $user->id, null, 'transfer', $transfer->id
                );
            }

            return $transfer;
        });
    }

    /**
     * @param array<int,int> $received variant_id => الكمية المستلمة فعلاً (الافتراضي كل المرسل)
     */
    public function receive(User $user, int $transferId, array $received): StockTransfer
    {
        return DB::transaction(function () use ($user, $transferId, $received) {
            $transfer = StockTransfer::whereKey($transferId)->lockForUpdate()->firstOrFail();

            abort_unless($transfer->status === 'in_transit', 422, 'هذا التحويل ليس في الطريق (تم استلامه أو إلغاؤه من قبل).');

            $to = StockLocation::make($transfer->to_type, $transfer->to_id);
            $to->assertAccess($user);

            $items = $transfer->items()->orderBy('variant_id')->get();
            $known = $items->pluck('variant_id')->all();
            abort_if(array_diff(array_keys($received), $known), 422, 'بعض الأصناف ليست ضمن هذا التحويل.');

            $discrepancy = false;

            foreach ($items as $item) {
                $qty = $received[$item->variant_id] ?? $item->quantity;
                abort_if($qty < 0 || $qty > $item->quantity, 422, 'الكمية المستلمة لا يمكن أن تزيد عن المرسلة.');

                $item->update(['received_quantity' => $qty]);

                if ($qty > 0) {
                    $this->stock->change($to, $item->variant_id, $qty, 'transfer_in', $user->id, null, 'transfer', $transfer->id);
                }

                $discrepancy = $discrepancy || $qty < $item->quantity;
            }

            $transfer->update([
                'status' => 'received',
                'received_by' => $user->id,
                'received_at' => now(),
                'has_discrepancy' => $discrepancy,
            ]);

            return $transfer;
        });
    }

    public function cancel(User $user, int $transferId): StockTransfer
    {
        return DB::transaction(function () use ($user, $transferId) {
            $transfer = StockTransfer::whereKey($transferId)->lockForUpdate()->firstOrFail();

            abort_unless($transfer->status === 'in_transit', 422, 'يمكن إلغاء التحويل وهو في الطريق فقط.');

            $from = StockLocation::make($transfer->from_type, $transfer->from_id);
            $from->assertAccess($user);

            foreach ($transfer->items()->orderBy('variant_id')->get() as $item) {
                $this->stock->change($from, $item->variant_id, $item->quantity, 'transfer_cancel', $user->id, null, 'transfer', $transfer->id);
            }

            $transfer->update(['status' => 'cancelled', 'cancelled_at' => now()]);

            return $transfer;
        });
    }
}

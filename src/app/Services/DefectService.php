<?php

namespace App\Services;

use App\Models\Defect;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\StockLocation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * الديفوهات: القطعة البايظة بتخرج من رصيد المكان (حركة "defect") وبتستنى قرار:
 * ترجع للمصنع/المورد (ولو حابب يتخصم تمنها من حسابه)، أو تتعدم (خسارة)، أو تتصلح وترجع للرف.
 */
class DefectService
{
    public function __construct(private StockService $stock, private LedgerService $ledger)
    {
    }

    public function register(User $user, StockLocation $location, int $variantId, int $qty, ?string $note, string $source = 'stock', ?int $returnId = null, bool $allowNegative = false): Defect
    {
        return DB::transaction(function () use ($user, $location, $variantId, $qty, $note, $source, $returnId, $allowNegative) {
            $variant = ProductVariant::withTrashed()->with('product')->findOrFail($variantId);
            $defect = Defect::create([
                'number' => 'D-' . str_pad((string) Counter::next(app(CurrentTenant::class)->id(), 'defect'), 5, '0', STR_PAD_LEFT),
                'location_type' => $location->type,
                'location_id' => $location->id,
                'variant_id' => $variantId,
                'quantity' => $qty,
                'unit_cost' => $variant->effectiveCostPrice($variant->product) ?? 0,
                'source' => $source,
                'sale_return_id' => $returnId,
                'status' => 'pending',
                'note' => $note,
                'user_id' => $user->id,
            ]);
            $this->stock->change($location, $variantId, -$qty, 'defect', $user->id, $note, 'defect', $defect->id, $allowNegative);
            Audit::log('defect_registered', $defect, [], ['number' => $defect->number, 'quantity' => $qty, 'source' => $source]);

            return $defect;
        });
    }

    /** إرجاع للمصنع/المورد: ولو credit = true تمن القطع (بالتكلفة) بيتخصم من حساب المورد */
    public function send(User $user, Collection $defects, int $supplierId, bool $credit, ?string $note): int
    {
        return DB::transaction(function () use ($user, $defects, $supplierId, $credit, $note) {
            $total = 0;
            foreach ($defects as $d) {
                $total += Money::cents($d->unit_cost) * $d->quantity;
                $d->update(['status' => 'sent', 'supplier_id' => $supplierId, 'supplier_credited' => $credit, 'resolve_note' => $note, 'resolved_by' => $user->id, 'resolved_at' => now()]);
            }
            if ($credit && $total > 0) {
                $this->ledger->supplier($supplierId, -$total, 'return', $user->id, trim('ديفوهات ' . $defects->pluck('number')->join('، ') . ($note ? " — $note" : '')), 'defect', $defects->first()->id);
            }
            Audit::log('defects_sent', $defects->first(), [], ['numbers' => $defects->pluck('number')->all(), 'supplier_id' => $supplierId, 'credit' => $credit ? Money::fmt($total) : null]);

            return $total;
        });
    }

    public function scrap(User $user, Defect $d, ?string $note): void
    {
        $d->update(['status' => 'scrapped', 'resolve_note' => $note, 'resolved_by' => $user->id, 'resolved_at' => now()]);
        Audit::log('defect_scrapped', $d, [], ['number' => $d->number, 'quantity' => $d->quantity]);
    }

    /** اتصلحت: ترجع لرصيد نفس المكان اللي اتشالت منه */
    public function restock(User $user, Defect $d, ?string $note): void
    {
        DB::transaction(function () use ($user, $d, $note) {
            $location = StockLocation::make($d->location_type, $d->location_id);
            $this->stock->change($location, $d->variant_id, $d->quantity, 'defect_restock', $user->id, $note, 'defect', $d->id, true);
            $d->update(['status' => 'restocked', 'resolve_note' => $note, 'resolved_by' => $user->id, 'resolved_at' => now()]);
            Audit::log('defect_restocked', $d, [], ['number' => $d->number, 'quantity' => $d->quantity]);
        });
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\ProductVariant;
use App\Models\StockReceipt;
use App\Models\Supplier;
use App\Services\LedgerService;
use App\Support\Money;
use App\Services\StockService;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\StockLocation;
use App\Support\StockPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventoryController extends Controller
{
    public function __construct(private StockService $stock, private LedgerService $ledger)
    {
    }

    /** أرصدة المخزون (مقيّدة بالمواقع المسموحة للمستخدم) */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'include_zero' => ['nullable', 'boolean'],
            'max_quantity' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = StockLevel::query()->with('variant.product', 'variant.size', 'variant.color');
        LocationAccess::scope($query, $request->user());

        if (! empty($data['location_type'])) {
            $query->where('location_type', $data['location_type']);
        }
        if (! empty($data['location_id'])) {
            $query->where('location_id', $data['location_id']);
        }
        if (! empty($data['variant_id'])) {
            $query->where('variant_id', $data['variant_id']);
        }
        if (! $request->boolean('include_zero')) {
            $query->where('quantity', '>', 0);
        }
        if (isset($data['max_quantity'])) {
            $query->where('quantity', '<=', $data['max_quantity']);
        }
        if (! empty($data['search'])) {
            $s = '%' . $data['search'] . '%';
            $query->whereHas('variant', function ($v) use ($s) {
                $v->where('sku', 'like', $s)->orWhere('barcode', 'like', $s)
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $s)->orWhere('code', 'like', $s));
            });
        }

        $page = $query->orderBy('location_type')->orderBy('location_id')->orderBy('variant_id')
            ->paginate($data['per_page'] ?? 50);

        $names = LocationAccess::names();

        return response()->json([
            'data' => $page->getCollection()->map(fn ($l) => [
                'location' => StockPresenter::location($l->location_type, $l->location_id, $names),
                'variant' => StockPresenter::variant($l->variant),
                'quantity' => $l->quantity,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * ملخص المخزون بنفس فلاتر الأرصدة: عدد القطع والأصناف، ولكل مكان.
     * ولو المستخدم يشوف الأرقام المالية: قيمة البضاعة بالتكلفة وبسعر البيع والمكسب المتوقع.
     */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate([
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $fin = app(\App\Services\ReportService::class)->financial($request->user());

        $q = StockLevel::query()
            ->join('product_variants as pv', 'pv.id', '=', 'stock_levels.variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->whereNull('pv.deleted_at')->whereNull('p.deleted_at')
            ->where('stock_levels.quantity', '>', 0);
        LocationAccess::scope($q, $request->user());
        if (! empty($data['location_type'])) {
            $q->where('stock_levels.location_type', $data['location_type']);
        }
        if (! empty($data['location_id'])) {
            $q->where('stock_levels.location_id', $data['location_id']);
        }
        if (! empty($data['search'])) {
            $s = '%' . $data['search'] . '%';
            $q->where(fn ($w) => $w->where('pv.sku', 'like', $s)->orWhere('pv.barcode', 'like', $s)->orWhere('p.name', 'like', $s)->orWhere('p.code', 'like', $s));
        }

        // عدد الأصناف الكلي (الصنف ممكن يبقى في أكتر من مكان)
        $totalVariants = (int) (clone $q)->distinct()->count('stock_levels.variant_id');

        $rows = $q->groupBy('stock_levels.location_type', 'stock_levels.location_id')
            ->selectRaw('stock_levels.location_type, stock_levels.location_id, sum(stock_levels.quantity) as units, count(distinct stock_levels.variant_id) as variants,
                sum(stock_levels.quantity * coalesce(pv.cost_price, p.cost_price, 0)) as cost,
                sum(stock_levels.quantity * coalesce(pv.sale_price, p.sale_price, 0)) as retail')
            ->get();

        $names = LocationAccess::names();
        $present = function ($units, $variants, $cost, $retail) use ($fin) {
            $out = ['units' => (int) $units, 'variants' => (int) $variants];
            if ($fin) {
                $c = Money::cents($cost ?? 0);
                $r = Money::cents($retail ?? 0);
                $out += ['cost_value' => Money::fmt($c), 'retail_value' => Money::fmt($r), 'profit' => Money::fmt($r - $c),
                    'margin' => $r > 0 ? round(($r - $c) * 100 / $r, 1) : 0];
            }

            return $out;
        };

        return response()->json([
            'financial' => $fin,
            'total' => $present($rows->sum('units'), $totalVariants, $rows->sum('cost'), $rows->sum('retail')),
            'locations' => $rows->sortByDesc('units')->map(fn ($r) => ['location' => StockPresenter::location($r->location_type, $r->location_id, $names)]
                + $present($r->units, $r->variants, $r->cost, $r->retail))->values(),
        ]);
    }

    /** سجل الحركات */
    public function movements(Request $request): JsonResponse
    {
        $data = $request->validate([
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = StockMovement::query()->with('variant.product', 'variant.size', 'variant.color', 'user:id,name');
        LocationAccess::scope($query, $request->user());

        foreach (['location_type', 'location_id', 'variant_id', 'type'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }

        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 50);
        $names = LocationAccess::names();

        return response()->json([
            'data' => $page->getCollection()->map(fn ($m) => [
                'id' => $m->id,
                'location' => StockPresenter::location($m->location_type, $m->location_id, $names),
                'variant' => StockPresenter::variant($m->variant),
                'type' => $m->type,
                'quantity_change' => $m->quantity_change,
                'quantity_after' => $m->quantity_after,
                'reference' => $m->reference_type ? ['type' => $m->reference_type, 'id' => $m->reference_id] : null,
                'user' => $m->user?->name,
                'note' => $m->note,
                'created_at' => $m->created_at,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * استلام بضاعة لمخزن أو فرع. لو مربوط بمورد: الإجمالي بيتسجل عليه كمديونية
     * والمدفوع بيتخصم منها، ولازم تكلفة كل صنف.
     */
    public function receive(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $user = $request->user();

        $data = $request->validate([
            'location.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['required', 'integer'],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'invoice_ref' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'paid_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'payment_method' => ['nullable', Rule::in(['cash', 'card', 'wallet', 'transfer'])],
            'update_cost' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $supplier = null;
        if (! empty($data['supplier_id'])) {
            abort_unless($user->is_owner || $user->can('suppliers.manage'), 403, 'ليس لديك صلاحية تسجيل مشتريات على مورد.');
            foreach ($data['items'] as $it) {
                abort_if(! isset($it['unit_cost']), 422, 'تكلفة الوحدة مطلوبة لكل صنف عند الشراء من مورد.');
            }
            $supplier = Supplier::findOrFail($data['supplier_id']);
        } elseif (isset($data['paid_amount']) && Money::cents($data['paid_amount']) > 0) {
            abort(422, 'المبلغ المدفوع يحتاج مورد.');
        }

        if ($request->boolean('update_cost')) {
            abort_unless($user->is_owner || $user->can('products.update'), 403, 'ليس لديك صلاحية تحديث التكلفة.');
        }

        $total = 0;
        foreach ($data['items'] as $it) {
            $total += Money::cents($it['unit_cost'] ?? 0) * $it['quantity'];
        }
        $paid = Money::cents($data['paid_amount'] ?? 0);
        abort_if($supplier && $paid > $total, 422, 'المدفوع أكبر من إجمالي الفاتورة.');
        abort_if($supplier && $paid > 0 && empty($data['payment_method']), 422, 'حدد طريقة الدفع.');

        $location = StockLocation::make($data['location']['type'], $data['location']['id']);
        $location->activeModel();
        $location->assertAccess($user);

        $receipt = DB::transaction(function () use ($data, $location, $request, $tid, $supplier, $total, $paid) {
            $receipt = StockReceipt::create([
                'number' => 'REC-' . str_pad((string) Counter::next($tid, 'receipt'), 6, '0', STR_PAD_LEFT),
                'location_type' => $location->type,
                'location_id' => $location->id,
                'supplier_id' => $supplier?->id,
                'supplier_name' => $supplier?->name ?? ($data['supplier_name'] ?? null),
                'invoice_ref' => $data['invoice_ref'] ?? null,
                'note' => $data['note'] ?? null,
                'total' => $supplier ? Money::fmt($total) : null,
                'paid_amount' => $supplier ? Money::fmt($paid) : null,
                'created_by' => $request->user()->id,
            ]);

            $items = $data['items'];
            usort($items, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);

            foreach ($items as $item) {
                $receipt->items()->create([
                    'variant_id' => $item['variant_id'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'] ?? null,
                ]);
                $this->stock->change($location, $item['variant_id'], $item['quantity'], 'receipt',
                    $request->user()->id, null, 'receipt', $receipt->id);

                if ($request->boolean('update_cost') && isset($item['unit_cost'])) {
                    ProductVariant::whereKey($item['variant_id'])->update(['cost_price' => Money::fmt(Money::cents($item['unit_cost']))]);
                }
            }

            if ($supplier) {
                $uid = $request->user()->id;
                $this->ledger->supplier($supplier->id, $total, 'purchase', $uid, $data['invoice_ref'] ?? null, 'receipt', $receipt->id);
                if ($paid > 0) {
                    $this->ledger->supplier($supplier->id, -$paid, 'payment', $uid, $data['invoice_ref'] ?? null, 'receipt', $receipt->id, $data['payment_method']);
                }
            }

            return $receipt;
        });

        return response()->json([
            'id' => $receipt->id,
            'number' => $receipt->number,
            'supplier_id' => $receipt->supplier_id,
            'total' => $receipt->total,
            'paid_amount' => $receipt->paid_amount,
            'supplier_balance' => $supplier ? Money::fmt(Money::cents($supplier->fresh()->balance)) : null,
            'items' => $receipt->items()->get(['variant_id', 'quantity', 'unit_cost']),
        ], 201);
    }

    /** تسوية يدوية (جرد/تالف/فقد): ضبط الرصيد على رقم أو تغيير بزيادة/نقص */
    public function adjust(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'location.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['required', 'integer'],
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'mode' => ['required', Rule::in(['set', 'change'])],
            'quantity' => ['required', 'integer', 'min:-1000000', 'max:1000000'],
            'reason' => ['required', Rule::in(['damaged', 'lost', 'found', 'count', 'other'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['mode'] === 'set' && $data['quantity'] < 0) {
            return response()->json(['message' => 'الكمية لا يمكن أن تكون سالبة.'], 422);
        }

        $location = StockLocation::make($data['location']['type'], $data['location']['id']);
        $location->model();
        $location->assertAccess($request->user());

        $note = $data['reason'] . (! empty($data['note']) ? ': ' . $data['note'] : '');
        $uid = $request->user()->id;

        $movement = $data['mode'] === 'set'
            ? $this->stock->setQuantity($location, $data['variant_id'], $data['quantity'], 'adjustment', $uid, $note)
            : $this->stock->change($location, $data['variant_id'], $data['quantity'], 'adjustment', $uid, $note);

        return response()->json([
            'changed' => $movement !== null,
            'quantity' => $this->stock->quantity($location, $data['variant_id']),
        ]);
    }
}

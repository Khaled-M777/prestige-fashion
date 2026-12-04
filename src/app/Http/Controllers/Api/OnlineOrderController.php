<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\OnlineOrder;
use App\Services\OnlineOrderService;
use App\Support\LocationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** صفحة طلبات الأونلاين في الكاشير */
class OnlineOrderController extends Controller
{
    public function __construct(private OnlineOrderService $orders)
    {
    }

    /** غير الأونر بيشوف الطلبات اللي لسه ماتوزعتش + طلبات فروعه */
    private function scoped(Request $request)
    {
        $q = OnlineOrder::query();
        $user = $request->user();
        if (! $user->is_owner && ! $user->can('sales.view_all_branches')) {
            $ids = LocationAccess::ids($user)['branch'];
            $q->where(fn ($w) => $w->whereNull('branch_id')->orWhereIn('branch_id', $ids ?: [0]));
        }

        return $q;
    }

    public function counts(Request $request): JsonResponse
    {
        $rows = $this->scoped($request)->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return response()->json(collect(OnlineOrder::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($rows[$s] ?? 0)]));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(OnlineOrder::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $q = $this->scoped($request)->with('branch:id,name')->withCount('items')->orderByDesc('id');
        if (! empty($data['status'])) {
            $q->where('status', $data['status']);
        }
        if (! empty($data['branch_id'])) {
            $q->where('branch_id', $data['branch_id']);
        }
        if (! empty($data['search'])) {
            $s = '%' . mb_strtolower(trim($data['search'])) . '%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(number) LIKE ?', [$s])->orWhereRaw('LOWER(external_id) LIKE ?', [$s])
                ->orWhereRaw('LOWER(customer_name) LIKE ?', [$s])->orWhere('customer_phone', 'like', $s));
        }

        $page = $q->paginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($o) => $this->summary($o))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $o = $this->scoped($request)->with(['branch:id,name', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'events'])->findOrFail($id);

        $variantIds = $o->items->pluck('variant_id')->all();
        $stock = $this->orders->branchStock($variantIds);
        $branches = Branch::where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $users = \App\Models\User::withTrashed()->whereIn('id', $o->events->pluck('user_id')->filter())->pluck('name', 'id');

        return response()->json(array_merge($this->summary($o), [
            'customer_email' => $o->customer_email,
            'address' => $o->address,
            'customer_note' => $o->customer_note,
            'staff_note' => $o->staff_note,
            'subtotal' => $o->subtotal,
            'discount' => $o->discount,
            'coupon' => $o->coupon,
            'promotions' => \App\Models\PromotionRedemption::where('online_order_id', $o->id)
                ->join('promotions', 'promotions.id', '=', 'promotion_redemptions.promotion_id')
                ->get(['promotions.name', 'promotion_redemptions.code', 'promotion_redemptions.amount'])
                ->map(fn ($r) => ['name' => $r->name, 'code' => $r->code, 'amount' => $r->amount])->values(),
            'shipping_fee' => $o->shipping_fee,
            'payment_reference' => $o->payment_reference,
            'cancel_reason' => $o->cancel_reason,
            'webhook_status' => $o->webhook_status,
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'variant_id' => $i->variant_id,
                'product' => $i->variant?->product?->name,
                'size' => $i->variant?->size?->name,
                'color' => $i->variant?->color?->name,
                'sku' => $i->variant?->sku,
                'barcode' => $i->variant?->barcode,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'discount' => $i->discount,
                'line_total' => $i->line_total,
            ])->values(),
            // لكل فرع: هل يقدر يجهّز الطلب كله؟ (للاختيار)
            'branches' => $branches->map(function ($b) use ($o, $stock) {
                $lines = $o->items->map(fn ($i) => ['variant_id' => $i->variant_id, 'qty' => (int) ($stock[$b->id][$i->variant_id] ?? 0)]);
                $full = $o->items->every(fn ($i) => ($stock[$b->id][$i->variant_id] ?? 0) >= $i->quantity);

                return ['id' => $b->id, 'name' => $b->name, 'can_fulfill' => $full, 'stock' => $lines->values()];
            })->values(),
            'events' => $o->events->map(fn ($e) => ['event' => $e->event, 'note' => $e->note, 'user' => $users[$e->user_id] ?? null, 'at' => $e->created_at?->toIso8601String()])->values(),
        ]));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $o = $this->scoped($request)->findOrFail($id);
        $data = $request->validate([
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'staff_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (array_key_exists('staff_note', $data)) {
            $o->update(['staff_note' => $data['staff_note']]);
        }
        if (array_key_exists('branch_id', $data) && (int) $data['branch_id'] !== (int) $o->branch_id) {
            $this->orders->setBranch($request->user(), $o->id, $data['branch_id'] ? (int) $data['branch_id'] : null);
        }

        return $this->show($request, $id);
    }

    public function action(Request $request, string $id, string $action): JsonResponse
    {
        $o = $this->scoped($request)->findOrFail($id);
        $user = $request->user();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
            'paid' => ['nullable', 'boolean'],
            'payment_status' => ['nullable', Rule::in(['pending', 'paid', 'refunded'])],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        match ($action) {
            'confirm' => $this->orders->confirm($user, $o->id),
            'ship' => $this->orders->ship($user, $o->id, isset($data['branch_id']) ? (int) $data['branch_id'] : null),
            'deliver' => $this->orders->deliver($user, $o->id, (bool) ($data['paid'] ?? false)),
            'cancel' => $this->orders->cancel($user, $o->id, $data['reason'] ?? null),
            'return' => $this->orders->returnOrder($user, $o->id, $data['reason'] ?? null),
            'payment' => $this->orders->setPayment($user, $o->id, $data['payment_status'] ?? abort(422, 'حدد حالة الدفع.'), $data['reference'] ?? null),
            default => abort(404),
        };

        return $this->show($request, $id);
    }

    private function summary(OnlineOrder $o): array
    {
        return [
            'id' => $o->id,
            'number' => $o->number,
            'external_id' => $o->external_id,
            'status' => $o->status,
            'customer_name' => $o->customer_name,
            'customer_phone' => $o->customer_phone,
            'city' => $o->city,
            'total' => $o->total,
            'payment_method' => $o->payment_method,
            'payment_status' => $o->payment_status,
            'source' => $o->source,
            'branch' => $o->branch ? ['id' => $o->branch->id, 'name' => $o->branch->name] : null,
            'items_count' => $o->items_count ?? $o->items()->count(),
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}

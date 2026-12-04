<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Color;
use App\Models\OnlineOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\OnlineOrderService;
use App\Services\PromotionService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API الموقع (سيرفر لسيرفر). الكاشير هو المرجع للمنتجات والأسعار والمتاح.
 *   GET  /api/storefront/v1/products        المنتجات النشطة بأصنافها وأسعارها والمتاح
 *   GET  /api/storefront/v1/stock           المتاح بس (أخف، للمزامنة المتكررة)
 *   POST /api/storefront/v1/orders          طلب جديد
 *   GET  /api/storefront/v1/orders/{ext}    حالة طلب
 *   POST /api/storefront/v1/orders/{ext}/cancel   إلغاء من الموقع (قبل الشحن بس)
 *   GET  /api/storefront/v1/promotions      العروض التلقائية الشغالة (للعرض في الموقع)
 *   POST /api/storefront/v1/cart/price      حساب العروض والكوبون على سلة
 */
class StorefrontController extends Controller
{
    public function __construct(private OnlineOrderService $orders, private PromotionService $promotions)
    {
    }

    /** العروض التلقائية الشغالة للموقع (الكوبونات مش بتظهر هنا) */
    public function promotions(): JsonResponse
    {
        $list = $this->promotions->activeAuto('online');

        return response()->json([
            'data' => $list->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->label ?: $p->name,
                'type' => $p->type,
                'value_type' => $p->value_type,
                'value' => $p->value,
                'scope' => $p->scope,
                'category_ids' => $p->category_ids ?? [],
                'product_ids' => $p->product_ids ?? [],
                'buy_qty' => $p->buy_qty,
                'get_qty' => $p->get_qty,
                'get_percent' => $p->get_percent,
                'min_subtotal' => $p->min_subtotal,
                'max_discount' => $p->max_discount,
                'ends_at' => $p->ends_at?->toIso8601String(),
            ])->values(),
            'has_coupons' => \App\Models\Promotion::whereNotNull('code')->where('is_active', true)->where('channel_online', true)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /** حساب السلة بالعروض والكوبون (من غير ما يتعمل طلب) */
    public function price(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:100'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'coupon' => ['nullable', 'string', 'max:40'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);
        [$lines, $r, $shares] = $this->orders->priceCart($data['items'], $data['coupon'] ?? null, $data['phone'] ?? null);

        return response()->json([
            'lines' => array_values(array_map(fn ($l) => [
                'variant_id' => $l['variant_id'],
                'quantity' => $l['quantity'],
                'unit_price' => Money::fmt($l['unit_price']),
                'discount' => Money::fmt($r['lines'][$l['variant_id']] + $shares[$l['variant_id']]),
                'item_discount' => Money::fmt($r['lines'][$l['variant_id']]),
            ], $lines)),
            'subtotal' => Money::fmt($r['subtotal']),
            'item_discount' => Money::fmt($r['discount'] - $r['order_discount']),
            'order_discount' => Money::fmt($r['order_discount']),
            'discount' => Money::fmt($r['discount']),
            'free_shipping' => $r['free_shipping'],
            'applied' => array_map(fn ($a) => ['id' => $a['id'], 'name' => $a['name'], 'type' => $a['type'], 'code' => $a['code'], 'amount' => Money::fmt($a['amount'])], $r['applied']),
            'coupon' => $r['coupon'],
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $since = ! empty($data['updated_since']) ? Carbon::parse($data['updated_since'])->utc() : null;

        // في المزامنة الجزئية بنرجّع المحذوف/الموقوف كمان (is_active=false) عشان الموقع يخفيه
        $q = Product::query()
            ->when($since, fn ($q) => $q->withTrashed())
            ->with(['category', 'variants' => fn ($v) => $v->when($since, fn ($q) => $q->withTrashed())->with(['size', 'color'])])
            ->orderBy('id');
        // فصل الفروع: الموقع بيعرض المشترك + منتجات الفروع اللي مخزونها متاح للموقع
        if (\App\Support\BranchContext::get()->enabled()) {
            $sb = (array) (\App\Models\OnlineSetting::current()->stock_branch_ids ?? []);
            if ($sb) {
                $q->whereIn('branch_scope', array_merge([0], array_map('intval', $sb)));
            }
        }
        if ($since) {
            $q->where(fn ($w) => $w->where('updated_at', '>=', $since)
                ->orWhereHas('variants', fn ($v) => $v->withTrashed()->where('updated_at', '>=', $since)));
        } else {
            $q->where('is_active', true);
        }

        $page = $q->paginate($data['per_page'] ?? 100);
        $avail = $this->orders->available($page->getCollection()->flatMap(fn ($p) => $p->variants->pluck('id'))->all());
        $hex = Color::pluck('hex', 'id');

        return response()->json([
            'data' => $page->getCollection()->map(fn (Product $p) => $this->presentProduct($p, $avail, $hex))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'server_time' => now()->toIso8601String()],
        ]);
    }

    private function presentProduct(Product $p, $avail, $hex): array
    {
        $pActive = (bool) $p->is_active && ! $p->trashed();

        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'description' => $p->description,
            'season' => $p->season,
            'category' => $p->category ? ['id' => $p->category->id, 'name' => $p->category->name] : null,
            'price' => $p->sale_price,
            'is_active' => $pActive,
            'updated_at' => $p->updated_at?->toIso8601String(),
            'variants' => $p->variants->map(function (ProductVariant $v) use ($p, $pActive, $avail, $hex) {
                $on = $pActive && (bool) $v->is_active && ! $v->trashed();

                return [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'barcode' => $v->barcode,
                    'size' => $v->size ? ['code' => $v->size->code, 'name' => $v->size->name, 'sort' => (int) $v->size->sort_order] : null,
                    'color' => $v->color ? ['code' => $v->color->code, 'name' => $v->color->name, 'hex' => $hex[$v->color->id] ?? null, 'sort' => (int) $v->color->sort_order] : null,
                    'price' => $v->effectiveSalePrice($p),
                    'is_active' => $on,
                    'available' => $on ? (int) ($avail[$v->id] ?? 0) : 0,
                ];
            })->values(),
        ];
    }

    public function stock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'barcodes' => ['nullable', 'string', 'max:5000'],
        ]);

        $q = ProductVariant::query()->where('is_active', true)->whereHas('product', fn ($p) => $p->where('is_active', true));
        if (! empty($data['barcodes'])) {
            $q->whereIn('barcode', array_slice(array_filter(array_map('trim', explode(',', $data['barcodes']))), 0, 500));
        }
        $variants = $q->get(['id', 'sku', 'barcode']);
        $avail = $this->orders->available($variants->pluck('id')->all());

        return response()->json([
            'data' => $variants->map(fn ($v) => ['variant_id' => $v->id, 'sku' => $v->sku, 'barcode' => $v->barcode, 'available' => (int) ($avail[$v->id] ?? 0)])->values(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function createOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'external_id' => ['required', 'string', 'max:100'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.phone' => ['required', 'string', 'max:30'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.city' => ['nullable', 'string', 'max:100'],
            'customer.address' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.barcode' => ['nullable', 'string', 'max:64'],
            'items.*.sku' => ['nullable', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'payment' => ['nullable', 'array'],
            'payment.method' => ['nullable', Rule::in(['cod', 'online', 'transfer', 'wallet', 'other'])],
            'payment.status' => ['nullable', Rule::in(['pending', 'paid'])],
            'payment.reference' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'max:100'],
            'coupon' => ['nullable', 'string', 'max:40'],
        ]);

        [$order, $created] = $this->orders->createFromStorefront($data);

        return response()->json($this->present($order->load('items.variant')), $created ? 201 : 200);
    }

    public function showOrder(string $externalId): JsonResponse
    {
        $order = OnlineOrder::where('external_id', $externalId)->with('items.variant')->firstOrFail();

        return response()->json($this->present($order));
    }

    public function cancelOrder(Request $request, string $externalId): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $order = OnlineOrder::where('external_id', $externalId)->firstOrFail();
        $order = $this->orders->cancel(null, $order->id, $data['reason'] ?? null, byStore: true);

        return response()->json($this->present($order->load('items.variant')));
    }

    /** نتيجة الدفع الأونلاين من الموقع (بعد ما بوابة الدفع تأكد) */
    public function paymentOrder(Request $request, string $externalId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['paid', 'failed'])],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $order = OnlineOrder::where('external_id', $externalId)->firstOrFail();
        $order = $this->orders->paymentFromStore($order->id, $data['status'], $data['reference'] ?? null);

        return response()->json($this->present($order->load('items.variant')));
    }

    private function present(OnlineOrder $o): array
    {
        return array_merge($this->orders->payload($o), [
            'subtotal' => $o->subtotal,
            'discount' => $o->discount,
            'shipping_fee' => $o->shipping_fee,
            'payment_method' => $o->payment_method,
            'payment_reference' => $o->payment_reference,
            'source' => $o->source,
            'coupon' => $o->coupon,
            'created_at' => $o->created_at?->toIso8601String(),
            'items' => $o->items->map(fn ($i) => [
                'variant_id' => $i->variant_id, 'sku' => $i->variant?->sku, 'barcode' => $i->variant?->barcode,
                'quantity' => $i->quantity, 'unit_price' => $i->unit_price, 'discount' => $i->discount, 'line_total' => $i->line_total,
            ])->values(),
        ]);
    }
}

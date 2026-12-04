<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Services\PromotionService;
use App\Services\SalesService;
use App\Support\Money;
use App\Support\CurrentTenant;
use App\Support\StockLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * بيانات شاشة البيع. أرصدة فرع الوردية المفتوحة كلها في طلب واحد خفيف
 * ({variant_id: qty}) عشان الكاشير يعرف المقاسات الخالصة مهما كان عدد الأصناف.
 */
class PosController extends Controller
{
    public function __construct(private SalesService $sales, private PromotionService $promotions)
    {
    }

    /** بحث سريع عن عميل من شاشة البيع (اسم/رقم)، للكاشير حتى لو مالوش صلاحية صفحة العملاء */
    public function customers(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $s = trim((string) ($data['search'] ?? ''));
        $rows = \App\Support\CustomerBranch::scope(Customer::query(), $request->user())->where('is_active', true)
            ->when($s !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'phone']);

        return response()->json(['data' => $rows]);
    }

    public function stock(Request $request): JsonResponse
    {
        $user = $request->user();
        $shift = $this->sales->openShiftFor($user);
        abort_unless($shift, 422, 'مفيش وردية مفتوحة.');

        StockLocation::make(StockLocation::BRANCH, $shift->branch_id)->assertAccess($user);

        $tenant = app(CurrentTenant::class)->get();

        $levels = DB::table('stock_levels')
            ->where('tenant_id', $tenant->id)
            ->where('location_type', StockLocation::BRANCH)
            ->where('location_id', $shift->branch_id)
            ->where('quantity', '!=', 0)
            ->pluck('quantity', 'variant_id')
            ->map(fn ($q) => (int) $q);

        return response()->json([
            'branch_id' => $shift->branch_id,
            'allow_negative' => (bool) ($tenant->settings['allow_negative_stock'] ?? false),
            // الصنف اللي مش موجود هنا رصيده صفر
            'levels' => (object) $levels->all(),
        ]);
    }

    /**
     * حساب العروض على سلة الكاشير قبل الدفع (نفس الحساب اللي بيحصل وقت البيع).
     * بيرجع خصم العروض لكل صنف + خصم الفاتورة + حالة الكوبون.
     */
    public function promotions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:200'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'coupon' => ['nullable', 'string', 'max:40'],
            'customer_id' => ['nullable', 'integer'],
        ]);
        $shift = $this->sales->openShiftFor($request->user());
        abort_unless($shift, 422, 'مفيش وردية مفتوحة.');

        $variants = ProductVariant::with('product')->whereIn('id', array_column($data['items'], 'variant_id'))->get()->keyBy('id');
        $lines = [];
        foreach ($data['items'] as $it) {
            $v = $variants->get($it['variant_id']);
            if (! $v) {
                continue;
            }
            $lines[] = [
                'variant_id' => $v->id, 'product_id' => $v->product_id, 'category_id' => $v->product?->category_id,
                'unit_price' => isset($it['unit_price']) ? Money::cents($it['unit_price']) : Money::cents($v->effectiveSalePrice($v->product)),
                'quantity' => $it['quantity'],
            ];
        }
        $customer = ! empty($data['customer_id']) ? Customer::find($data['customer_id']) : null;
        $r = $this->promotions->evaluate($lines, [
            'channel' => 'pos', 'branch_id' => $shift->branch_id, 'code' => $data['coupon'] ?? null,
            'customer_key' => $customer ? 'customer:' . $customer->id : null,
        ]);

        return response()->json([
            'lines' => array_map(fn ($l, $k) => ['variant_id' => $l['variant_id'], 'discount' => Money::fmt($r['lines'][$k])], $lines, array_keys($lines)),
            'order_discount' => Money::fmt($r['order_discount']),
            'discount' => Money::fmt($r['discount']),
            'applied' => array_map(fn ($a) => $a + ['amount_fmt' => Money::fmt($a['amount'])], $r['applied']),
            'coupon' => $r['coupon'],
        ]);
    }
}

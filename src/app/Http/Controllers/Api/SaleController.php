<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\SalesService;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\StockPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    private const METHODS = ['cash', 'card', 'wallet', 'transfer', 'credit'];

    public function __construct(private SalesService $sales)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['completed', 'voided'])],
            'number' => ['nullable', 'string', 'max:20'],
            'customer' => ['nullable', 'string', 'max:100'], // اسم أو رقم تليفون العميل
            'shift_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Sale::query()->with('user:id,name', 'customer:id,name,phone', 'exchanges.shift');

        if (! empty($data['customer_id'])) {
            $query->where('customer_id', $data['customer_id']);
        }

        if (! $request->user()->is_owner) {
            $query->whereIn('branch_id', LocationAccess::ids($request->user())['branch']);
        }
        foreach (['branch_id', 'status'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        // فواتير الوردية = اللي اتباعت فيها + اللي اتعمل عليها استبدال فيها (حتى لو من وردية قديمة)
        if (! empty($data['shift_id'])) {
            $sid = (int) $data['shift_id'];
            $query->where(fn ($w) => $w->where('shift_id', $sid)->orWhereHas('exchanges', fn ($x) => $x->where('shift_id', $sid)));
        }
        if (! empty($data['number'])) {
            $query->where(fn ($w) => $w->where('number', 'like', '%' . $data['number'] . '%')->orWhere('offline_ref', 'like', '%' . $data['number'] . '%'));
        }
        if (! empty($data['customer'])) {
            $c = '%' . trim($data['customer']) . '%';
            $digits = preg_replace('/\D/', '', $data['customer']);
            $query->whereHas('customer', fn ($q) => $q->where('name', 'like', $c)
                ->when(strlen($digits) >= 3, fn ($w) => $w->orWhere('phone', 'like', '%' . $digits . '%')));
        }
        // التاريخ بتوقيت المحل (مش UTC): فواتير بعد نص الليل بتتحسب على يومها الصح
        if (! empty($data['from']) || ! empty($data['to'])) {
            $tz = app(\App\Services\ReportService::class)->timezone();
            if (! empty($data['from'])) {
                $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($data['from'], $tz)->startOfDay()->utc());
            }
            if (! empty($data['to'])) {
                $query->where('created_at', '<', \Illuminate\Support\Carbon::parse($data['to'], $tz)->startOfDay()->addDay()->utc());
            }
        }

        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($s) => $this->summary($s))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $sale = Sale::with('user:id,name', 'customer:id,name,phone', 'payments', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'returns.items', 'exchanges.items', 'exchanges.user:id,name', 'exchanges.shift')->findOrFail($id);
        abort_unless($request->user()->canAccessBranch($sale->branch_id), 403, 'ليس لديك صلاحية على هذه الفاتورة.');

        return response()->json($this->detail($sale));
    }

    public function store(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'client_uuid' => ['nullable', 'string', 'max:64'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['required', 'array', 'min:1', 'max:6'],
            'payments.*.method' => ['required', Rule::in(self::METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'coupon' => ['nullable', 'string', 'max:40'],
            // عميل جديد من شاشة البيع (لو مختارش عميل موجود): بيتسجل أو بيتلاقي برقم التليفون
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_with:customer', 'string', 'max:255'],
            'customer.phone' => ['required_with:customer', 'string', 'regex:/^\+?[0-9][0-9 \-]{5,19}$/'],
        ], ['customer.phone.regex' => 'رقم التليفون مش مظبوط.', 'customer.phone.required_with' => 'اكتب رقم تليفون العميل.', 'customer.name.required_with' => 'اكتب اسم العميل.']);

        if (empty($data['customer_id']) && ! empty($data['customer'])) {
            $data['customer_id'] = $this->findOrCreateCustomer($data['customer']['name'], $data['customer']['phone'], $request->user())->id;
        }
        unset($data['customer']);

        if (empty($data['customer_id']) && data_get($request->user()->tenant?->settings, 'require_customer')) {
            throw ValidationException::withMessages(['customer_id' => ['لازم تختار العميل أو تكتب اسمه ورقمه قبل إنهاء الفاتورة.']]);
        }

        [$sale, $created] = $this->sales->create($request->user(), $data);

        $sale->load('user:id,name', 'customer:id,name,phone', 'payments', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'returns.items', 'exchanges');

        $body = $this->detail($sale);
        // ?receipt=1: الإيصال بيرجع مع الرد، فالطباعة تبدأ على طول من غير طلب تاني
        if ($request->boolean('receipt')) {
            $body['receipt_html'] = app(ReceiptController::class)->htmlFor($sale);
        }

        return response()->json($body, $created ? 201 : 200);
    }

    public function void(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $sale = $this->sales->void($request->user(), (int) $id, $data['reason']);

        return response()->json($this->summary($sale->load('user:id,name')));
    }

    public function refund(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'refund_method' => ['required', Rule::in(self::METHODS)],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.defective' => ['boolean'],
        ]);

        $return = $this->sales->refund($request->user(), (int) $id, $data['items'], $data['refund_method'], $data['reason'] ?? null);

        return response()->json($this->presentReturn($return->load('items')), 201);
    }

    /** استبدال على نفس الفاتورة: الفاتورة بتتعدّل والفرق بيتسجّل على الوردية الحالية */
    public function exchange(Request $request, $id): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'client_uuid' => ['nullable', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:200'],
            'method' => ['nullable', Rule::in(['cash', 'card', 'wallet', 'transfer', 'credit'])],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.defective' => ['boolean'],
            'new_items' => ['required', 'array', 'min:1', 'max:200'],
            'new_items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)],
            'new_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'new_items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'new_items.*.discount' => ['nullable', 'numeric', 'min:0'],
        ], [], ['new_items' => 'القطع الجديدة', 'items' => 'القطع المرتجعة']);
        abort_unless($request->user()->can('sales.create'), 403, 'الاستبدال محتاج صلاحية البيع كمان.');

        [$sale, $exchange, $created] = $this->sales->exchange($request->user(), (int) $id, $data);
        $sale->load('user:id,name', 'customer:id,name,phone', 'payments', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'returns.items', 'exchanges.items', 'exchanges.user:id,name', 'exchanges.shift');

        $body = $this->detail($sale) + ['exchange' => $this->presentExchange($exchange->load('items', 'user:id,name', 'shift'))];
        if ($request->boolean('receipt')) {
            $body['receipt_html'] = app(ReceiptController::class)->htmlFor($sale);
        }

        return response()->json($body, $created ? 201 : 200);
    }

    private function presentExchange(\App\Models\SaleExchange $x): array
    {
        $tz = app(\App\Services\ReportService::class)->timezone();

        return [
            'id' => $x->id,
            'number' => $x->number,
            'sale_id' => $x->sale_id,
            'shift_id' => $x->shift_id,
            'shift_opened_at' => $x->relationLoaded('shift') ? $x->shift?->opened_at : null,
            'user' => $x->relationLoaded('user') ? $x->user?->name : null,
            'date' => $x->created_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'returned_total' => $x->returned_total,
            'new_total' => $x->new_total,
            'difference' => $x->difference,
            'method' => $x->method,
            'reason' => $x->reason,
            'items' => $x->relationLoaded('items') ? $x->items->map(fn ($i) => [
                'direction' => $i->direction, 'variant_id' => $i->variant_id, 'quantity' => $i->quantity, 'amount' => $i->amount, 'defective' => $i->defective,
            ])->values() : [],
        ];
    }

    private function summary(Sale $s): array
    {
        return [
            'id' => $s->id,
            'number' => $s->number,
            'status' => $s->status,
            'branch_id' => $s->branch_id,
            'shift_id' => $s->shift_id,
            'cashier' => $s->user?->name,
            'customer' => $s->customer_id && $s->relationLoaded('customer') && $s->customer
                ? ['id' => $s->customer->id, 'name' => $s->customer->name, 'phone' => $s->customer->phone] : null,
            'subtotal' => $s->subtotal,
            'discount_total' => $s->discount_total,
            'total' => $s->total,
            'tax_rate' => $s->tax_rate,
            'tax_total' => $s->tax_total,
            'paid_total' => $s->paid_total,
            'change_due' => $s->change_due,
            'created_at' => $s->created_at,
            'offline_ref' => $s->offline_ref,
            'exchanges' => $s->relationLoaded('exchanges') ? $s->exchanges->map(fn ($x) => [
                'number' => $x->number, 'shift_id' => $x->shift_id, 'difference' => $x->difference, 'method' => $x->method, 'created_at' => $x->created_at,
            ])->values() : [],
            'void_reason' => $s->void_reason,
        ];
    }

    /** نفس شكل تفاصيل الفاتورة (للنسخة الأوفلاين) */
    public function presentDetail(Sale $s): array
    {
        return $this->detail($s);
    }

    private function detail(Sale $s): array
    {
        return $this->summary($s) + [
            'note' => $s->note,
            'coupon' => $s->coupon,
            'promotions' => \App\Models\PromotionRedemption::where('sale_id', $s->id)
                ->join('promotions', 'promotions.id', '=', 'promotion_redemptions.promotion_id')
                ->get(['promotions.name', 'promotions.label', 'promotion_redemptions.code', 'promotion_redemptions.amount'])
                ->map(fn ($r) => ['name' => $r->label ?: $r->name, 'code' => $r->code, 'amount' => $r->amount])->values(),
            'items' => $s->items->map(fn ($i) => [
                'id' => $i->id,
                'variant' => StockPresenter::variant($i->variant),
                'quantity' => $i->quantity,
                'returned_quantity' => $i->returned_quantity,
                'unit_price' => $i->unit_price,
                'discount' => $i->discount,
                'line_total' => $i->line_total,
            ])->values(),
            'payments' => $s->payments->map(fn ($p) => ['method' => $p->method, 'amount' => $p->amount])->values(),
            'returns' => $s->returns->map(fn ($r) => $this->presentReturn($r))->values(),
            'exchanges' => $s->relationLoaded('exchanges') ? $s->exchanges->map(fn ($x) => $this->presentExchange($x))->values() : [],
        ];
    }

    private function presentReturn(SaleReturn $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'sale_id' => $r->sale_id,
            'refund_method' => $r->refund_method,
            'refund_total' => $r->refund_total,
            'reason' => $r->reason,
            'items' => $r->items->map(fn ($i) => ['sale_item_id' => $i->sale_item_id, 'quantity' => $i->quantity, 'amount' => $i->amount])->values(),
        ];
    }

    /** عميل بنفس الرقم موجود؟ نستخدمه (ولو كان متمسوح نرجّعه)، وإلا نسجّل عميل جديد */
    private function findOrCreateCustomer(string $name, string $phone, \App\Models\User $user): Customer
    {
        $phone = preg_replace('/[\s\-]/', '', $phone);
        $c = Customer::withTrashed()->where('phone', $phone)->whereIn('branch_scope', array_unique([0, \App\Support\CustomerBranch::scopeKey($user)]))->orderByDesc('branch_scope')->first();
        if ($c) {
            if ($c->trashed()) {
                $c->restore();
            }

            return $c;
        }

        return Customer::create(['name' => trim($name), 'phone' => $phone, 'is_active' => true] + \App\Support\CustomerBranch::attrs($user));
    }
}

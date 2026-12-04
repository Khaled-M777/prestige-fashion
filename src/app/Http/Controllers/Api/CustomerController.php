<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\Sale;
use App\Services\LedgerService;
use App\Services\SalesService;
use App\Support\CurrentTenant;
use App\Support\CustomerBranch;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function __construct(private LedgerService $ledger, private SalesService $sales)
    {
    }

    private ?int $scopeKey = null;

    private function rules(?int $ignoreId = null): array
    {
        $tid = app(CurrentTenant::class)->id();

        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('customers', 'phone')->where('tenant_id', $tid)
                ->where('branch_scope', $this->scopeKey ?? 0)->ignore($ignoreId)],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'is_active' => ['boolean'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'has_debt' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CustomerBranch::scope(Customer::query(), $request->user());

        if (! empty($data['search'])) {
            $s = '%' . $data['search'] . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $s)->orWhere('phone', 'like', $s));
        }
        if ($request->boolean('has_debt')) {
            $query->where('balance', '>', 0);
        }

        $totalDebt = Money::cents((clone $query)->where('balance', '>', 0)->sum('balance'));
        $page = $query->orderBy('name')->paginate($data['per_page'] ?? 30);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($c) => $this->present($c))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'total_debt' => Money::fmt($totalDebt)],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $customer = CustomerBranch::scope(Customer::query(), $request->user())->findOrFail($id);

        $stats = Sale::where('customer_id', $customer->id)->where('status', 'completed')
            ->selectRaw('count(*) as invoices, coalesce(sum(total), 0) as spent')->first();

        $recent = Sale::where('customer_id', $customer->id)->orderByDesc('id')->limit(10)
            ->get(['id', 'number', 'status', 'total', 'created_at']);

        return response()->json($this->present($customer) + [
            'invoices' => (int) $stats->invoices,
            'total_spent' => Money::fmt(Money::cents($stats->spent)),
            'recent_sales' => $recent,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->scopeKey = CustomerBranch::scopeKey($request->user());
        $customer = Customer::create($request->validate($this->rules()) + CustomerBranch::attrs($request->user()));

        return response()->json($this->present($customer->fresh()), 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $customer = CustomerBranch::scope(Customer::query(), $request->user())->findOrFail($id);
        $this->scopeKey = (int) $customer->branch_scope;
        $rules = collect($this->rules($customer->id))->map(fn ($r, $k) => $k === 'is_active' ? $r : array_merge(['sometimes'], $r))->all();
        $customer->update($request->validate($rules));

        return response()->json($this->present($customer->fresh()));
    }

    public function destroy($id): JsonResponse
    {
        $customer = Customer::findOrFail($id);
        abort_if(Money::cents($customer->balance) !== 0, 422, 'لا يمكن حذف عميل له رصيد. سدّد أو سوّي الرصيد أولاً.');
        $customer->delete();

        return response()->json(['message' => 'تم حذف العميل.']);
    }

    public function ledger(Request $request, $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);

        $page = CustomerTransaction::where('customer_id', $customer->id)->with('user:id,name')
            ->orderByDesc('id')->paginate(min((int) $request->query('per_page', 50), 200));

        return response()->json([
            'customer' => $this->present($customer),
            'data' => $page->getCollection()->map(fn ($t) => [
                'id' => $t->id, 'type' => $t->type, 'amount' => Money::fmt(Money::cents($t->amount)), 'balance_after' => Money::fmt(Money::cents($t->balance_after)),
                'method' => $t->method, 'note' => $t->note, 'user' => $t->user?->name, 'created_at' => $t->created_at,
                'reference' => $t->reference_type ? ['type' => $t->reference_type, 'id' => $t->reference_id] : null,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** تحصيل جزء من الدين أو كله. بيدخل في وردية المستخدم المفتوحة (الكاش بيزود الدرج). */
    public function pay(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'method' => ['required', Rule::in(['cash', 'card', 'wallet', 'transfer'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $shift = $this->sales->openShiftFor($request->user());
        abort_unless($shift, 422, 'لازم تفتح وردية الأول لتحصيل دفعة.');
        abort_unless($request->user()->canAccessBranch($shift->branch_id), 403, 'ليس لديك صلاحية على هذا الفرع.');

        $customer = Customer::findOrFail($id);
        $amount = Money::cents($data['amount']);
        abort_if($amount > Money::cents($customer->balance), 422, 'المبلغ أكبر من المديونية الحالية (' . Money::fmt(Money::cents($customer->balance)) . ').');

        $this->ledger->customer($customer->id, -$amount, 'payment', $request->user()->id, $data['note'] ?? null,
            'shift', $shift->id, $data['method'], $shift->id);

        return response()->json($this->present($customer->fresh()));
    }

    /** تسوية يدوية للرصيد (بسبب لازم). موجب يزود الدين، سالب يقلله. */
    public function adjust(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'max:100000000', 'min:-100000000', 'not_in:0'],
            'note' => ['required', 'string', 'max:255'],
        ]);

        $customer = Customer::findOrFail($id);
        $this->ledger->customer($customer->id, Money::cents($data['amount']), 'adjustment', $request->user()->id, $data['note']);

        return response()->json($this->present($customer->fresh()));
    }

    private function present(Customer $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'email' => $c->email,
            'address' => $c->address, 'notes' => $c->notes, 'is_active' => $c->is_active,
            'credit_limit' => Money::fmt(Money::cents($c->credit_limit)),
            'balance' => Money::fmt(Money::cents($c->balance)),
        ];
    }
}

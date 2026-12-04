<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Services\LedgerService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\StockLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupplierController extends Controller
{
    public function __construct(private LedgerService $ledger, private StockService $stock)
    {
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'branch_scope' => ['sometimes', 'integer', 'min:0'], // فصل الفروع: المالك يحدد المورد تبع أنهي فرع (0 = مشترك)
        ];
    }

    private function checkScope(Request $request, array $data): void
    {
        if (array_key_exists('branch_scope', $data)) {
            abort_unless($request->user()->is_owner, 403, 'المالك بس اللي يحدد المورد تبع أنهي فرع.');
            abort_if($data['branch_scope'] && ! \App\Models\Branch::whereKey($data['branch_scope'])->exists(), 422, 'فرع غير موجود.');
        }
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'has_balance' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Supplier::query();
        if (! empty($data['search'])) {
            $s = '%' . $data['search'] . '%';
            $query->where(fn ($q) => $q->where('name', 'like', $s)->orWhere('phone', 'like', $s));
        }
        if ($request->boolean('has_balance')) {
            $query->where('balance', '>', 0);
        }

        $totalOwed = Money::cents((clone $query)->where('balance', '>', 0)->sum('balance'));
        $page = $query->orderBy('name')->paginate($data['per_page'] ?? 30);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($s) => $this->present($s))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'total_owed' => Money::fmt($totalOwed)],
        ]);
    }

    public function show($id): JsonResponse
    {
        return response()->json($this->present(Supplier::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $this->checkScope($request, $data);
        $supplier = Supplier::create($data);

        return response()->json($this->present($supplier->fresh()), 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $supplier = Supplier::findOrFail($id);
        $rules = collect($this->rules())->map(fn ($r, $k) => $k === 'is_active' ? $r : array_merge(['sometimes'], $r))->all();
        $data = $request->validate($rules);
        $this->checkScope($request, $data);
        $supplier->update($data);

        return response()->json($this->present($supplier->fresh()));
    }

    public function destroy($id): JsonResponse
    {
        $supplier = Supplier::findOrFail($id);
        abort_if(Money::cents($supplier->balance) !== 0, 422, 'لا يمكن حذف مورد له رصيد. سدّد أو سوّي الرصيد أولاً.');
        $supplier->delete();

        return response()->json(['message' => 'تم حذف المورد.']);
    }

    public function ledger(Request $request, $id): JsonResponse
    {
        $supplier = Supplier::findOrFail($id);

        $page = SupplierTransaction::where('supplier_id', $supplier->id)->with('user:id,name')
            ->orderByDesc('id')->paginate(min((int) $request->query('per_page', 50), 200));

        return response()->json([
            'supplier' => $this->present($supplier),
            'data' => $page->getCollection()->map(fn ($t) => [
                'id' => $t->id, 'type' => $t->type, 'amount' => Money::fmt(Money::cents($t->amount)), 'balance_after' => Money::fmt(Money::cents($t->balance_after)),
                'method' => $t->method, 'note' => $t->note, 'user' => $t->user?->name, 'created_at' => $t->created_at,
                'reference' => $t->reference_type ? ['type' => $t->reference_type, 'id' => $t->reference_id] : null,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** سداد جزء من اللي علينا للمورد أو كله */
    public function pay(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'method' => ['required', Rule::in(['cash', 'card', 'wallet', 'transfer'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $supplier = Supplier::findOrFail($id);
        $amount = Money::cents($data['amount']);
        abort_if($amount > Money::cents($supplier->balance), 422, 'المبلغ أكبر من المستحق للمورد (' . Money::fmt(Money::cents($supplier->balance)) . ').');

        $this->ledger->supplier($supplier->id, -$amount, 'payment', $request->user()->id, $data['note'] ?? null, null, null, $data['method']);

        return response()->json($this->present($supplier->fresh()));
    }

    /** مرتجع بضاعة للمورد: بيخصم من المخزون وبيقلل اللي علينا */
    public function returnGoods(Request $request, $id): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'location.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        $supplier = Supplier::findOrFail($id);
        $location = StockLocation::make($data['location']['type'], $data['location']['id']);
        $location->model();
        $location->assertAccess($request->user());

        $items = $data['items'];
        usort($items, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);

        DB::transaction(function () use ($items, $location, $supplier, $request, $data) {
            $total = 0;
            foreach ($items as $it) {
                $total += Money::cents($it['unit_cost']) * $it['quantity'];
                $this->stock->change($location, $it['variant_id'], -$it['quantity'], 'supplier_return',
                    $request->user()->id, $data['note'] ?? null, 'supplier', $supplier->id);
            }
            $this->ledger->supplier($supplier->id, -$total, 'return', $request->user()->id, $data['note'] ?? null);
        });

        return response()->json($this->present($supplier->fresh()));
    }

    private function present(Supplier $s): array
    {
        return [
            'id' => $s->id, 'name' => $s->name, 'phone' => $s->phone, 'email' => $s->email,
            'address' => $s->address, 'notes' => $s->notes, 'is_active' => $s->is_active,
            'balance' => Money::fmt(Money::cents($s->balance)),
            'branch_scope' => (int) ($s->branch_scope ?? 0),
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Shift;
use App\Services\ReportService;
use App\Services\SalesService;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    public function __construct(private SalesService $sales, private ReportService $reports)
    {
    }

    // ---- التصنيفات ----
    public function categories(): JsonResponse
    {
        return response()->json(ExpenseCategory::orderBy('name')->get(['id', 'name']));
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')->where('tenant_id', $tid)]]);

        return response()->json(ExpenseCategory::create($data)->only(['id', 'name']), 201);
    }

    public function updateCategory(Request $request, $id): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $category = ExpenseCategory::findOrFail($id);
        $data = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')->where('tenant_id', $tid)->ignore($category->id)]]);
        $category->update($data);

        return response()->json($category->only(['id', 'name']));
    }

    public function destroyCategory($id): JsonResponse
    {
        $category = ExpenseCategory::findOrFail($id);
        abort_if(Expense::withTrashed()->where('category_id', $category->id)->exists(), 422, 'لا يمكن حذف تصنيف عليه مصروفات.');
        $category->delete();

        return response()->json(['message' => 'تم حذف التصنيف.']);
    }

    // ---- المصروفات ----
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $query = Expense::query()->with('category:id,name');

        if (! $this->seesAllBranches($user)) {
            $query->whereIn('branch_id', LocationAccess::ids($user)['branch']);
        }
        // فصل الفروع: مصروفات الفرع الحالي بس (المصروفات العامة من غير فرع بتظهر في الكل)
        if (empty($data['branch_id']) && ($cb = \App\Support\BranchContext::get()->branch())) {
            $query->where(fn ($w) => $w->where('branch_id', $cb)->orWhereNull('branch_id'));
        }
        foreach (['branch_id', 'category_id'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['from'])) {
            $query->where('spent_on', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->where('spent_on', '<=', $data['to']);
        }

        $total = Money::cents((clone $query)->sum('amount'));
        $page = $query->orderByDesc('spent_on')->orderByDesc('id')->paginate($data['per_page'] ?? 30);
        $branches = Branch::withTrashed()->pluck('name', 'id')->all();

        return response()->json([
            'data' => $page->getCollection()->map(fn ($e) => $this->present($e, $branches))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'amount_total' => Money::fmt($total)],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $user = $request->user();

        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tid)],
            'branch_id' => ['nullable', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'method' => ['required', Rule::in(['cash', 'card', 'wallet', 'transfer'])],
            'from_drawer' => ['nullable', 'boolean'],
            'spent_on' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        $branchId = $data['branch_id'] ?? null;
        if ($branchId) {
            $this->reports->branchIds($user, (int) $branchId); // بيرفض لو الفرع مش مسموح
            abort_unless(Branch::find($branchId)?->is_active, 422, 'الفرع غير موجود أو غير نشط.');
        } else {
            abort_unless($this->seesAllBranches($user), 403, 'المصروف العام (من غير فرع) محتاج صلاحية كل الفروع.');
        }

        $shiftId = null;
        if ($request->boolean('from_drawer')) {
            abort_unless($data['method'] === 'cash' && $branchId, 422, 'الدفع من الدرج لازم يكون كاش ومحدد عليه فرع.');
            $shift = $this->sales->openShiftFor($user);
            abort_unless($shift && $shift->branch_id === (int) $branchId, 422, 'لازم تفتح وردية في نفس الفرع للدفع من الدرج.');
            $shiftId = $shift->id;
        }

        $expense = Expense::create([
            'category_id' => $data['category_id'],
            'branch_id' => $branchId,
            'amount' => Money::fmt(Money::cents($data['amount'])),
            'method' => $data['method'],
            'shift_id' => $shiftId,
            'spent_on' => $data['spent_on'] ?? (\App\Support\Offline::at() ?? Carbon::now())->copy()->setTimezone($this->reports->timezone())->toDateString(),
            'description' => $data['description'] ?? null,
            'reference' => $data['reference'] ?? null,
            'created_by' => $user->id,
        ]);

        return response()->json($this->present($expense->load('category:id,name'), Branch::withTrashed()->pluck('name', 'id')->all()), 201);
    }

    /** المبلغ والفرع مابيتعدلوش (احذف وسجل من جديد)؛ بيتعدل التصنيف والوصف والمرجع والتاريخ */
    public function update(Request $request, $id): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $expense = $this->visible($request, $id);

        $data = $request->validate([
            'category_id' => ['sometimes', 'integer', Rule::exists('expense_categories', 'id')->where('tenant_id', $tid)],
            'spent_on' => ['sometimes', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $expense->update($data);

        return response()->json($this->present($expense->fresh()->load('category:id,name'), Branch::withTrashed()->pluck('name', 'id')->all()));
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $expense = $this->visible($request, $id);

        if ($expense->shift_id) {
            abort_unless(Shift::whereKey($expense->shift_id)->where('status', 'open')->exists(), 422, 'لا يمكن حذف مصروف من وردية مغلقة.');
        }
        $expense->delete();

        return response()->json(['message' => 'تم حذف المصروف.']);
    }

    private function visible(Request $request, $id): Expense
    {
        $expense = Expense::findOrFail($id);
        $user = $request->user();

        $ok = $expense->branch_id ? $user->canAccessBranch($expense->branch_id) : $this->seesAllBranches($user);
        abort_unless($ok, 403, 'ليس لديك صلاحية على هذا المصروف.');

        return $expense;
    }

    private function seesAllBranches($user): bool
    {
        return $user->is_owner || $user->can('sales.view_all_branches');
    }

    private function present(Expense $e, array $branches): array
    {
        return [
            'id' => $e->id,
            'category' => $e->category ? ['id' => $e->category->id, 'name' => $e->category->name] : null,
            'branch' => $e->branch_id ? ['id' => $e->branch_id, 'name' => $branches[$e->branch_id] ?? null] : null,
            'amount' => Money::fmt(Money::cents($e->amount)),
            'method' => $e->method,
            'from_drawer' => (bool) $e->shift_id,
            'spent_on' => $e->spent_on?->toDateString(),
            'description' => $e->description,
            'reference' => $e->reference,
        ];
    }
}

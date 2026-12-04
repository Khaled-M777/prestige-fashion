<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PayrollEntry;
use App\Models\Shift;
use App\Services\ReportService;
use App\Services\SalesService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\TenantSettings;
use App\Support\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * الموظفين (غير حسابات الدخول): الاسم والتليفون إجباري والباقي اختياري.
 * المرتبات: مرتب، سلفة، خصم، مكافأة — بتتسجل على شهر، واختياري تتسجّل مصروف (إعداد employees.payroll_expense).
 * الحضور: اختياري (إعداد employees.attendance).
 */
class EmployeeController extends Controller
{
    public const TYPES = ['salary', 'advance', 'deduction', 'bonus'];

    /** الأنواع اللي فيها فلوس طالعة للموظف (ممكن تتسجّل مصروف) */
    private const PAID_OUT = ['salary', 'advance', 'bonus'];

    public function __construct(private ReportService $reports, private SalesService $sales)
    {
    }

    private function settings(): array
    {
        $raw = DB::table('tenants')->where('id', app(CurrentTenant::class)->id())->value('settings');
        $s = is_string($raw) ? json_decode($raw, true) : (array) $raw;

        return array_replace_recursive(TenantSettings::DEFAULTS['employees'], $s['employees'] ?? []);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 \-]{5,25}$/'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('tenant_id', app(CurrentTenant::class)->id())],
            'job_title' => ['nullable', 'string', 'max:100'],
            'salary' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'hired_on' => ['nullable', 'date_format:Y-m-d'],
            'address' => ['nullable', 'string', 'max:255'],
            'national_id' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }

    /** غير المالك يشوف موظفين فروعه (واللي مالهمش فرع) */
    private function visible(Request $request)
    {
        $q = Employee::query();
        $user = $request->user();
        if (! $user->is_owner) {
            $ids = $user->branches()->pluck('branches.id');
            $q->where(fn ($w) => $w->whereNull('branch_id')->orWhereIn('branch_id', $ids));
        }
        // فصل الفروع: موظفين الفرع الحالي بس
        if ($cb = \App\Support\BranchContext::get()->branch()) {
            $q->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $cb));
        }

        return $q;
    }

    private function month(?string $m): string
    {
        return $m && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : Carbon::now($this->reports->timezone())->format('Y-m');
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
            'active' => ['nullable', 'boolean'],
            'month' => ['nullable', 'string'],
        ]);
        $month = $this->month($data['month'] ?? null);

        $q = $this->visible($request);
        if (! empty($data['search'])) {
            $s = '%' . trim($data['search']) . '%';
            $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('phone', 'like', $s)->orWhere('job_title', 'like', $s));
        }
        if (! empty($data['branch_id'])) {
            $q->where('branch_id', $data['branch_id']);
        }
        if ($request->has('active')) {
            $q->where('is_active', $request->boolean('active'));
        }

        $rows = $q->orderByDesc('is_active')->orderBy('name')->get();
        $totals = $this->totals($rows->pluck('id')->all(), $month);
        $branches = Branch::withTrashed()->pluck('name', 'id');

        $list = $rows->map(fn ($e) => $this->present($e, $branches) + ['month' => $this->monthSummary($e, $totals[$e->id] ?? [])])->values();

        return response()->json([
            'month' => $month,
            'data' => $list,
            'summary' => [
                'employees' => $rows->where('is_active', true)->count(),
                'salaries' => Money::fmt($rows->where('is_active', true)->sum(fn ($e) => Money::cents($e->salary))),
                'paid' => Money::fmt($list->sum(fn ($r) => Money::cents($r['month']['paid_out']))),
                'remaining' => Money::fmt($list->sum(fn ($r) => max(0, Money::cents($r['month']['remaining'])))),
            ],
            'settings' => $this->settings(),
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $e = $this->visible($request)->findOrFail($id);
        $month = $this->month($request->query('month'));
        $entries = PayrollEntry::where('employee_id', $e->id)->where('period', $month)->orderByDesc('entry_date')->orderByDesc('id')->get();
        $totals = $this->totals([$e->id], $month)[$e->id] ?? [];

        $att = null;
        if ($this->settings()['attendance']) {
            $att = Attendance::where('employee_id', $e->id)->whereBetween('work_date', [$month . '-01', Carbon::parse($month . '-01')->endOfMonth()->toDateString()])->orderBy('work_date')->get()
                ->map(fn ($a) => $this->presentAttendance($a))->values();
        }

        return response()->json($this->present($e, Branch::withTrashed()->pluck('name', 'id')) + [
            'month' => $month,
            'summary' => $this->monthSummary($e, $totals),
            'entries' => $entries->map(fn ($p) => $this->presentEntry($p))->values(),
            'attendance' => $att,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $this->assertBranch($request, $data['branch_id'] ?? null);
        $e = Employee::create($this->clean($data));
        Audit::log('employee_created', $e, [], ['name' => $e->name]);

        return response()->json($this->present($e->fresh(), Branch::withTrashed()->pluck('name', 'id')), 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $e = $this->visible($request)->findOrFail($id);
        $rules = collect($this->rules())->map(fn ($r, $k) => $k === 'is_active' ? $r : array_merge(['sometimes'], $r))->all();
        $data = $request->validate($rules);
        if (array_key_exists('branch_id', $data)) {
            $this->assertBranch($request, $data['branch_id']);
        }
        $e->update($this->clean($data));

        return response()->json($this->present($e->fresh(), Branch::withTrashed()->pluck('name', 'id')));
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $e = $this->visible($request)->findOrFail($id);
        $e->delete(); // حذف ناعم: سجل المرتبات بيفضل في المصروفات والتقارير
        Audit::log('employee_deleted', $e, ['name' => $e->name], []);

        return response()->json(['message' => 'تم حذف الموظف.']);
    }

    // ---- المرتبات ----
    public function addEntry(Request $request, $id): JsonResponse
    {
        $e = $this->visible($request)->findOrFail($id);
        $data = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'entry_date' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', Rule::in(['cash', 'card', 'wallet', 'transfer'])],
            'from_drawer' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user();
        $tz = $this->reports->timezone();
        $date = $data['entry_date'] ?? Carbon::now($tz)->toDateString();
        $paidOut = in_array($data['type'], self::PAID_OUT, true);
        $method = $paidOut ? ($data['method'] ?? 'cash') : null;

        $entry = DB::transaction(function () use ($e, $data, $user, $date, $paidOut, $method, $request) {
            $shiftId = null;
            if ($paidOut && $request->boolean('from_drawer')) {
                abort_unless($method === 'cash', 422, 'الصرف من الدرج لازم يكون كاش.');
                $shift = $this->sales->openShiftFor($user, $e->branch_id);
                abort_unless($shift, 422, 'مفيش وردية مفتوحة في فرع الموظف عشان تصرف من الدرج.');
                Shift::whereKey($shift->id)->lockForUpdate()->first();
                $shiftId = $shift->id;
            }

            $expenseId = null;
            // اختياري من الإعدادات: الفلوس اللي بتطلع للموظف بتتسجّل مصروف (والصرف من الدرج بيقلّل نقدية الوردية)
            if ($paidOut && ($this->settings()['payroll_expense'] || $shiftId)) {
                $cat = ExpenseCategory::firstOrCreate(['name' => 'مرتبات وسلف']);
                $expenseId = Expense::create([
                    'category_id' => $cat->id,
                    'branch_id' => $e->branch_id,
                    'amount' => Money::fmt(Money::cents($data['amount'])),
                    'method' => $method,
                    'shift_id' => $shiftId,
                    'spent_on' => $date,
                    'description' => ['salary' => 'مرتب', 'advance' => 'سلفة', 'bonus' => 'مكافأة'][$data['type']] . ' - ' . $e->name,
                    'reference' => 'employee:' . $e->id,
                    'created_by' => $user->id,
                ])->id;
            }

            return PayrollEntry::create([
                'employee_id' => $e->id,
                'type' => $data['type'],
                'amount' => Money::fmt(Money::cents($data['amount'])),
                'period' => $data['period'] ?? substr($date, 0, 7),
                'entry_date' => $date,
                'method' => $method,
                'shift_id' => $shiftId,
                'expense_id' => $expenseId,
                'note' => $data['note'] ?? null,
                'created_by' => $user->id,
            ]);
        });

        Audit::log('payroll_' . $entry->type, $e, [], ['amount' => $entry->amount, 'period' => $entry->period, 'method' => $entry->method]);

        return response()->json($this->presentEntry($entry), 201);
    }

    public function deleteEntry(Request $request, $id): JsonResponse
    {
        $entry = PayrollEntry::findOrFail($id);
        $this->visible($request)->findOrFail($entry->employee_id);
        if ($entry->shift_id) {
            abort_unless(Shift::whereKey($entry->shift_id)->where('status', 'open')->exists(), 422, 'لا يمكن حذف صرف من درج وردية مغلقة.');
        }
        DB::transaction(function () use ($entry) {
            if ($entry->expense_id) {
                Expense::whereKey($entry->expense_id)->first()?->delete();
            }
            $entry->delete();
        });
        Audit::log('payroll_deleted', $entry, ['type' => $entry->type, 'amount' => $entry->amount], []);

        return response()->json(['message' => 'تم الحذف.']);
    }

    // ---- الحضور (لو مفعّل) ----
    public function attendance(Request $request): JsonResponse
    {
        abort_unless($this->settings()['attendance'], 422, 'الحضور والانصراف مش مفعّل من الإعدادات.');
        $date = $request->query('date') ?: Carbon::now($this->reports->timezone())->toDateString();
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 422, 'تاريخ غير صحيح.');

        $q = $this->visible($request)->where('is_active', true);
        if ($b = (int) $request->query('branch_id')) {
            $q->where('branch_id', $b);
        }
        $emps = $q->orderBy('name')->get();
        $rows = Attendance::whereIn('employee_id', $emps->pluck('id'))->whereDate('work_date', $date)->get()->keyBy('employee_id');

        return response()->json([
            'date' => $date,
            'data' => $emps->map(fn ($e) => ['employee' => ['id' => $e->id, 'name' => $e->name, 'job_title' => $e->job_title, 'branch_id' => $e->branch_id],
                'record' => isset($rows[$e->id]) ? $this->presentAttendance($rows[$e->id]) : null])->values(),
        ]);
    }

    /** action: in (حضور دلوقتي) | out (انصراف دلوقتي) | absent | leave — أو check_in/check_out صريحين */
    public function mark(Request $request): JsonResponse
    {
        abort_unless($this->settings()['attendance'], 422, 'الحضور والانصراف مش مفعّل من الإعدادات.');
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'action' => ['required', Rule::in(['in', 'out', 'absent', 'leave', 'clear'])],
            'at' => ['nullable', 'date'], // وقت فعلي (أوفلاين بيبعت وقت التسجيل الحقيقي)
            'note' => ['nullable', 'string', 'max:255'],
            'client_uuid' => ['nullable', 'string', 'max:64'],
        ]);
        $e = $this->visible($request)->findOrFail($data['employee_id']);
        $tz = $this->reports->timezone();
        $at = ! empty($data['at']) ? Carbon::parse($data['at'])->utc() : now();
        $date = $data['date'] ?? $at->copy()->setTimezone($tz)->toDateString();

        $rec = Attendance::firstOrNew(['employee_id' => $e->id, 'work_date' => $date]);
        if ($data['action'] === 'clear') {
            if ($rec->exists) {
                $rec->delete();
            }

            return response()->json(['record' => null]);
        }
        $rec->fill(['branch_id' => $e->branch_id, 'created_by' => $request->user()->id, 'note' => $data['note'] ?? $rec->note]);
        match ($data['action']) {
            'in' => $rec->fill(['status' => 'present', 'check_in' => $rec->check_in ?? $at]),
            'out' => $rec->fill(['status' => 'present', 'check_in' => $rec->check_in ?? $at, 'check_out' => $at]),
            'absent' => $rec->fill(['status' => 'absent', 'check_in' => null, 'check_out' => null]),
            'leave' => $rec->fill(['status' => 'leave', 'check_in' => null, 'check_out' => null]),
        };
        $rec->save();

        return response()->json(['record' => $this->presentAttendance($rec->fresh())]);
    }

    // ---- helpers ----
    private function assertBranch(Request $request, $branchId): void
    {
        $u = $request->user();
        if ($branchId) {
            abort_unless($u->canAccessBranch((int) $branchId), 403, 'ليس لديك صلاحية على هذا الفرع.');
        } else {
            abort_unless($u->is_owner, 422, 'اختار فرع الموظف.');
        }
    }

    private function clean(array $d): array
    {
        if (isset($d['phone'])) {
            $d['phone'] = preg_replace('/[\s\-]/', '', $d['phone']);
        }
        if (array_key_exists('salary', $d)) {
            $d['salary'] = Money::fmt(Money::cents($d['salary'] ?? 0));
        }

        return $d;
    }

    /** @return array<int, array<string,int>> مجموع كل نوع لكل موظف في الشهر (بالقرش) */
    private function totals(array $ids, string $month): array
    {
        $out = [];
        if (! $ids) {
            return $out;
        }
        foreach (PayrollEntry::whereIn('employee_id', $ids)->where('period', $month)
            ->selectRaw('employee_id, type, sum(amount) as total')->groupBy('employee_id', 'type')->get() as $r) {
            $out[$r->employee_id][$r->type] = Money::cents($r->total);
        }

        return $out;
    }

    /** المستحق = الأساسي + المكافآت − الخصومات − السلف − المرتب اللي اتصرف */
    private function monthSummary(Employee $e, array $t): array
    {
        $base = Money::cents($e->salary);
        $bonus = $t['bonus'] ?? 0;
        $deduct = $t['deduction'] ?? 0;
        $adv = $t['advance'] ?? 0;
        $paid = $t['salary'] ?? 0;
        $due = $base + $bonus - $deduct;

        return [
            'base' => Money::fmt($base), 'bonus' => Money::fmt($bonus), 'deduction' => Money::fmt($deduct),
            'advance' => Money::fmt($adv), 'salary_paid' => Money::fmt($paid),
            'due' => Money::fmt($due), 'paid_out' => Money::fmt($adv + $paid),
            'remaining' => Money::fmt($due - $adv - $paid),
        ];
    }

    private function present(Employee $e, $branches): array
    {
        return [
            'id' => $e->id, 'name' => $e->name, 'phone' => $e->phone, 'branch_id' => $e->branch_id,
            'branch' => $e->branch_id ? ($branches[$e->branch_id] ?? null) : null,
            'job_title' => $e->job_title, 'salary' => $e->salary, 'hired_on' => $e->hired_on?->toDateString(),
            'address' => $e->address, 'national_id' => $e->national_id, 'notes' => $e->notes, 'is_active' => (bool) $e->is_active,
        ];
    }

    private function presentEntry(PayrollEntry $p): array
    {
        return [
            'id' => $p->id, 'type' => $p->type, 'amount' => $p->amount, 'period' => $p->period,
            'entry_date' => $p->entry_date?->toDateString(), 'method' => $p->method, 'from_drawer' => (bool) $p->shift_id,
            'as_expense' => (bool) $p->expense_id, 'note' => $p->note,
        ];
    }

    private function presentAttendance(Attendance $a): array
    {
        return [
            'id' => $a->id, 'date' => $a->work_date?->toDateString(), 'status' => $a->status,
            'check_in' => $a->check_in, 'check_out' => $a->check_out, 'note' => $a->note,
            'hours' => $a->check_in && $a->check_out ? round($a->check_in->diffInMinutes($a->check_out) / 60, 1) : null,
        ];
    }
}

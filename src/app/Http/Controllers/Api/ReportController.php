<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Supplier;
use App\Models\ProductVariant;
use App\Models\Shift;
use App\Models\StockLevel;
use App\Models\User;
use App\Services\ReportService;
use App\Support\LocationAccess;
use App\Support\Money;
use App\Support\StockPresenter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(private ReportService $reports)
    {
    }

    /** أرقام لوحة المالك: اليوم + آخر 7 أيام + تنبيهات */
    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'low_threshold' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $user = $request->user();
        $tz = $this->reports->timezone();
        $today = Carbon::now($tz)->toDateString();
        $financial = $this->reports->financial($user);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);
        $avg = fn (array $r) => $r + ['avg_invoice' => $r['invoices'] > 0 ? Money::fmt((int) round(Money::cents($r['sales']) / $r['invoices'])) : '0.00'];

        // فترة من / إلى (الداشبورد الجديدة): كل الأرقام محسوبة على الفترة دي
        $range = null;
        if (! empty($data['from']) || ! empty($data['to'])) {
            $rFrom = $data['from'] ?? $data['to'];
            $rTo = $data['to'] ?? $rFrom;
            [$start, $end] = $this->reports->window($rFrom, $rTo);
            $g = $this->reports->grouped($this->reports->raw($ids, $start, $end), 'day', $financial, $rFrom, $rTo);
            $range = ['from' => $rFrom, 'to' => $rTo, 'rows' => $g['rows'], 'totals' => $avg($g['totals'])];
        }

        $days = [];
        $todayRow = null;
        if (! $range) {
            $from = Carbon::now($tz)->subDays(6)->toDateString();
            [$start, $end] = $this->reports->window($from, $today);
            $days = $this->reports->grouped($this->reports->raw($ids, $start, $end), 'day', $financial, $from, $today)['rows'];
            $todayRow = end($days);
        }

        $thr = $data['low_threshold'] ?? 3;
        $low = StockLevel::query();
        LocationAccess::scope($low, $user);
        $low->where('quantity', '>', 0)->where('quantity', '<=', $thr);
        if (! empty($data['branch_id'])) {
            $low->where('location_type', 'branch')->where('location_id', $data['branch_id']);
        }

        $openShifts = Shift::where('status', 'open')->whereIn('branch_id', $ids)->count();

        return response()->json(array_filter([
            'timezone' => $tz,
            'date' => $today,
            'today' => $todayRow ? $avg($todayRow) : null,
            'last_7_days' => $range ? null : $days,
            'range' => $range,
            'open_shifts' => $openShifts,
            'low_stock_count' => $low->count(),
        ], fn ($v) => $v !== null));
    }

    /** مبيعات مجمعة حسب يوم / فرع / كاشير / طريقة دفع */
    public function sales(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'group_by' => ['nullable', Rule::in(['day', 'branch', 'cashier', 'method'])],
        ]);

        $user = $request->user();
        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        $groupBy = $data['group_by'] ?? 'day';

        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);

        $body = $groupBy === 'method'
            ? $this->byMethod($ids, $start, $end)
            : $this->reports->grouped($this->reports->raw($ids, $start, $end), $groupBy, $this->reports->financial($user), $from, $to);

        return response()->json(['from' => $from, 'to' => $to, 'timezone' => $this->reports->timezone(), 'group_by' => $groupBy] + $body);
    }

    private function byMethod(array $ids, Carbon $start, Carbon $end): array
    {
        $tid = $this->reports->tenantId();
        $from = $start->toDateTimeString();
        $to = $end->toDateTimeString();

        $received = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.tenant_id', $tid)->where('s.status', 'completed')
            ->where('s.created_at', '>=', $from)->where('s.created_at', '<', $to)->whereIn('s.branch_id', $ids)
            ->groupBy('p.method')->selectRaw('p.method, sum(p.amount) as total')->get()
            ->mapWithKeys(fn ($r) => [$r->method => Money::cents($r->total)])->all();

        $change = Money::cents(DB::table('sales')->where('tenant_id', $tid)->where('status', 'completed')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->whereIn('branch_id', $ids)->sum('change_due'));

        $refunded = DB::table('sale_returns')->where('tenant_id', $tid)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->whereIn('branch_id', $ids)
            ->groupBy('refund_method')->selectRaw('refund_method as method, sum(refund_total) as total')->get()
            ->mapWithKeys(fn ($r) => [$r->method => Money::cents($r->total)])->all();

        // البيع بالأجل مش فلوس مستلمة: بنفصله عن الإجمالي
        $creditSold = $received['credit'] ?? 0;
        $creditRefunded = $refunded['credit'] ?? 0;
        unset($received['credit'], $refunded['credit']);

        // الباقي بيتدفع كاش فبيتخصم من الكاش المستلم
        $received['cash'] = ($received['cash'] ?? 0) - $change;

        $rows = [];
        $tot = ['received' => 0, 'refunded' => 0];
        foreach (array_unique([...array_keys($received), ...array_keys($refunded)]) as $m) {
            $in = $received[$m] ?? 0;
            $out = $refunded[$m] ?? 0;
            $tot['received'] += $in;
            $tot['refunded'] += $out;
            $rows[] = ['key' => $m, 'label' => $m, 'received' => Money::fmt($in), 'refunded' => Money::fmt($out), 'net' => Money::fmt($in - $out)];
        }

        return ['rows' => $rows, 'totals' => [
            'received' => Money::fmt($tot['received']), 'refunded' => Money::fmt($tot['refunded']),
            'net' => Money::fmt($tot['received'] - $tot['refunded']),
        ], 'credit' => [
            'sold_on_credit' => Money::fmt($creditSold), 'refunded_to_credit' => Money::fmt($creditRefunded),
            'net' => Money::fmt($creditSold - $creditRefunded),
        ]];
    }

    /** الأصناف الأكثر/الأقل مبيعاً (بعد خصم المرتجعات) */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(['qty', 'revenue', 'profit'])],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $financial = $this->reports->financial($user);
        $sort = $data['sort'] ?? 'qty';
        abort_if($sort === 'profit' && ! $financial, 403, 'ليس لديك صلاحية على بيانات الربح.');

        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);

        $tid = $this->reports->tenantId();
        $f = $start->toDateTimeString();
        $t = $end->toDateTimeString();

        $sold = DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.tenant_id', $tid)->where('s.status', 'completed')
            ->where('s.created_at', '>=', $f)->where('s.created_at', '<', $t)->whereIn('s.branch_id', $ids)
            ->groupBy('si.variant_id')
            ->selectRaw('si.variant_id, sum(si.quantity) as qty, sum(si.line_total) as revenue, sum(coalesce(si.unit_cost, 0) * si.quantity) as cogs')
            ->get()->keyBy('variant_id');

        $ret = DB::table('sale_return_items as ri')->join('sale_returns as r', 'r.id', '=', 'ri.return_id')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->where('r.tenant_id', $tid)
            ->where('r.created_at', '>=', $f)->where('r.created_at', '<', $t)->whereIn('r.branch_id', $ids)
            ->groupBy('ri.variant_id')
            ->selectRaw('ri.variant_id, sum(ri.quantity) as qty, sum(ri.amount) as amount, sum(coalesce(si.unit_cost, 0) * ri.quantity) as cogs')
            ->get()->keyBy('variant_id');

        $rows = [];
        foreach ($sold->keys()->merge($ret->keys())->unique() as $vid) {
            $s = $sold[$vid] ?? null;
            $r = $ret[$vid] ?? null;
            $qty = (int) ($s->qty ?? 0) - (int) ($r->qty ?? 0);
            $revenue = Money::cents($s->revenue ?? 0) - Money::cents($r->amount ?? 0);
            $cogs = Money::cents($s->cogs ?? 0) - Money::cents($r->cogs ?? 0);
            $rows[] = ['variant_id' => $vid, 'sold' => (int) ($s->qty ?? 0), 'returned' => (int) ($r->qty ?? 0),
                'qty' => $qty, 'revenue' => $revenue, 'profit' => $revenue - $cogs];
        }

        $dir = ($data['order'] ?? 'desc') === 'asc' ? 1 : -1;
        usort($rows, fn ($a, $b) => $dir * ($a[$sort] <=> $b[$sort]));
        $rows = array_slice($rows, 0, $data['limit'] ?? 20);

        $variants = ProductVariant::withTrashed()->with('product', 'size', 'color')
            ->whereIn('id', array_column($rows, 'variant_id'))->get()->keyBy('id');

        return response()->json([
            'from' => $from, 'to' => $to, 'sort' => $sort,
            'data' => array_map(function ($r) use ($variants, $financial) {
                $out = [
                    'variant' => StockPresenter::variant($variants[$r['variant_id']] ?? null),
                    'sold' => $r['sold'], 'returned' => $r['returned'], 'net_qty' => $r['qty'],
                    'revenue' => Money::fmt($r['revenue']),
                ];
                if ($financial) {
                    $out['profit'] = Money::fmt($r['profit']);
                }

                return $out;
            }, $rows),
        ]);
    }

    /** المخزون: القليل، الراكد، والقيمة (القيمة للمالي بس) */
    public function stock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
            'low_threshold' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'slow_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $user = $request->user();
        $thr = $data['low_threshold'] ?? 3;
        $days = $data['slow_days'] ?? 30;
        $branchIds = $this->reports->branchIds($user, null);
        $names = LocationAccess::names();

        $base = function () use ($user, $data) {
            $q = StockLevel::query();
            LocationAccess::scope($q, $user);
            if (! empty($data['location_type'])) {
                $q->where('stock_levels.location_type', $data['location_type']);
            }
            if (! empty($data['location_id'])) {
                $q->where('stock_levels.location_id', $data['location_id']);
            }

            return $q;
        };

        $low = $base()->with('variant.product', 'variant.size', 'variant.color')
            ->where('quantity', '<=', $thr)->orderBy('quantity')->limit(200)->get();

        $since = Carbon::now()->subDays($days)->toDateTimeString();
        $tid = $this->reports->tenantId();

        $slowRows = $base()->selectRaw('stock_levels.variant_id, sum(stock_levels.quantity) as qty')
            ->groupBy('stock_levels.variant_id')->havingRaw('sum(stock_levels.quantity) > 0')
            ->whereNotExists(function ($q) use ($tid, $since, $branchIds) {
                $q->select(DB::raw(1))->from('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')
                    ->whereColumn('si.variant_id', 'stock_levels.variant_id')
                    ->where('s.tenant_id', $tid)->where('s.status', 'completed')
                    ->where('s.created_at', '>=', $since)->whereIn('s.branch_id', $branchIds);
            })
            ->orderByDesc('qty')->limit(100)->get();

        $slowVariants = ProductVariant::withTrashed()->with('product', 'size', 'color')
            ->whereIn('id', $slowRows->pluck('variant_id'))->get()->keyBy('id');

        $units = (int) $base()->where('stock_levels.quantity', '>', 0)->sum('stock_levels.quantity');

        $out = [
            'low_threshold' => $thr,
            'slow_days' => $days,
            'total_units' => $units,
            'low' => $low->map(fn ($l) => [
                'location' => StockPresenter::location($l->location_type, $l->location_id, $names),
                'variant' => StockPresenter::variant($l->variant),
                'quantity' => $l->quantity,
            ])->values(),
            'slow' => $slowRows->map(fn ($r) => [
                'variant' => StockPresenter::variant($slowVariants[$r->variant_id] ?? null),
                'quantity' => (int) $r->qty,
            ])->values(),
        ];

        if ($this->reports->financial($user)) {
            $row = $base()
                ->join('product_variants as pv', 'pv.id', '=', 'stock_levels.variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('stock_levels.quantity', '>', 0)
                ->selectRaw('sum(stock_levels.quantity * coalesce(pv.cost_price, p.cost_price, 0)) as value')
                ->first();
            $out['stock_value'] = Money::fmt(Money::cents($row->value ?? 0));
        }

        return response()->json($out);
    }

    /** الورديات المقفولة وفروقات النقدية */
    public function shifts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);

        $shifts = Shift::where('status', 'closed')
            ->where('closed_at', '>=', $start->toDateTimeString())->where('closed_at', '<', $end->toDateTimeString())
            ->whereIn('branch_id', $ids)->orderBy('closed_at')->get();

        $branches = Branch::withTrashed()->pluck('name', 'id')->all();
        $users = User::withTrashed()->pluck('name', 'id')->all();

        $short = 0;
        $over = 0;
        $rows = $shifts->map(function ($s) use ($branches, $users, &$short, &$over) {
            $diff = Money::cents($s->difference);
            $diff < 0 ? $short += $diff : $over += $diff;

            return [
                'id' => $s->id,
                'branch' => $branches[$s->branch_id] ?? null,
                'cashier' => $users[$s->user_id] ?? null,
                'opened_at' => $s->opened_at, 'closed_at' => $s->closed_at,
                'opening_cash' => Money::fmt(Money::cents($s->opening_cash)),
                'expected_cash' => Money::fmt(Money::cents($s->expected_cash)),
                'closing_cash' => Money::fmt(Money::cents($s->closing_cash)),
                'difference' => Money::fmt($diff),
            ];
        })->values();

        return response()->json([
            'from' => $from, 'to' => $to,
            'rows' => $rows,
            'totals' => [
                'shifts' => $rows->count(),
                'shortage' => Money::fmt($short),
                'overage' => Money::fmt($over),
                'net_difference' => Money::fmt($short + $over),
            ],
        ]);
    }

    /** الأرباح والخسائر: صافي المبيعات - التكلفة - المصروفات */
    public function profitLoss(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->reports->financial($user), 403, 'ليس لديك صلاحية على البيانات المالية.');

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);

        $t = $this->reports->grouped($this->reports->raw($ids, $start, $end), 'branch', true, $from, $to)['totals'];
        $netSales = Money::cents($t['net']);
        $cogs = Money::cents($t['cogs']);

        $expenses = $this->expenseQuery($user, $from, $to, $data['branch_id'] ?? null);
        $byCategory = (clone $expenses)->join('expense_categories as c', 'c.id', '=', 'expenses.category_id')
            ->groupBy('c.id', 'c.name')->selectRaw('c.id, c.name, sum(expenses.amount) as total')->orderByDesc('total')->get();
        $expTotal = Money::cents((clone $expenses)->sum('expenses.amount'));

        $gross = $netSales - $cogs;

        return response()->json([
            'from' => $from, 'to' => $to,
            'sales' => $t['sales'], 'returns' => $t['returns'], 'net_sales' => Money::fmt($netSales),
            'cogs' => Money::fmt($cogs),
            'gross_profit' => Money::fmt($gross),
            'expenses' => Money::fmt($expTotal),
            'expenses_by_category' => $byCategory->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'total' => Money::fmt(Money::cents($r->total))])->values(),
            'net_profit' => Money::fmt($gross - $expTotal),
            'lines_without_cost' => $t['lines_without_cost'],
        ]);
    }

    /** تقرير المصروفات حسب التصنيف والفرع */
    public function expenses(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        $this->reports->window($from, $to); // للتحقق من المدى

        $q = $this->expenseQuery($user, $from, $to, $data['branch_id'] ?? null);
        $cats = (clone $q)->join('expense_categories as c', 'c.id', '=', 'expenses.category_id')
            ->groupBy('c.id', 'c.name')->selectRaw('c.id, c.name, sum(expenses.amount) as total, count(*) as n')->orderByDesc('total')->get();
        $branches = Branch::withTrashed()->pluck('name', 'id')->all();
        $byBranch = (clone $q)->groupBy('expenses.branch_id')->selectRaw('expenses.branch_id, sum(expenses.amount) as total')->orderByDesc('total')->get();
        $byMethod = (clone $q)->groupBy('expenses.method')->selectRaw('expenses.method, sum(expenses.amount) as total')->get();

        return response()->json([
            'from' => $from, 'to' => $to,
            'total' => Money::fmt(Money::cents((clone $q)->sum('expenses.amount'))),
            'by_category' => $cats->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'count' => (int) $r->n, 'total' => Money::fmt(Money::cents($r->total))])->values(),
            'by_branch' => $byBranch->map(fn ($r) => ['branch_id' => $r->branch_id, 'name' => $r->branch_id ? ($branches[$r->branch_id] ?? null) : 'general', 'total' => Money::fmt(Money::cents($r->total))])->values(),
            'by_method' => $byMethod->map(fn ($r) => ['method' => $r->method, 'total' => Money::fmt(Money::cents($r->total))])->values(),
        ]);
    }

    /** ضريبة القيمة المضافة للفترة (الأسعار شاملة الضريبة): المحصَّلة على المبيعات - المستردة على المرتجعات */
    public function tax(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->reports->financial($user), 403, 'ليس لديك صلاحية على البيانات المالية.');

        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $today = Carbon::now($this->reports->timezone())->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $data['branch_id'] ?? null);
        $tid = $this->reports->tenantId();
        $f = $start->toDateTimeString();
        $t = $end->toDateTimeString();
        $tz = $this->reports->timezone();

        $sales = DB::table('sales')->where('tenant_id', $tid)->where('status', 'completed')
            ->where('created_at', '>=', $f)->where('created_at', '<', $t)->whereIn('branch_id', $ids)
            ->get(['id', 'branch_id', 'total', 'tax_rate', 'tax_total', 'created_at']);
        $returns = DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.tenant_id', $tid)->where('r.created_at', '>=', $f)->where('r.created_at', '<', $t)->whereIn('r.branch_id', $ids)
            ->get(['r.refund_total', 's.tax_rate', 'r.created_at']);

        $days = [];
        $blank = fn () => ['sales' => 0, 'taxed_sales' => 0, 'tax' => 0, 'returns' => 0, 'tax_returned' => 0];
        $day = fn ($utc) => Carbon::parse($utc, 'UTC')->setTimezone($tz)->toDateString();

        foreach ($sales as $s) {
            $d = $day($s->created_at);
            $days[$d] ??= $blank();
            $days[$d]['sales'] += Money::cents($s->total);
            if ($s->tax_rate !== null) {
                $days[$d]['taxed_sales'] += Money::cents($s->total);
            }
            $days[$d]['tax'] += Money::cents($s->tax_total);
        }
        foreach ($returns as $r) {
            $d = $day($r->created_at);
            $days[$d] ??= $blank();
            $days[$d]['returns'] += Money::cents($r->refund_total);
            $days[$d]['tax_returned'] += \App\Support\Tax::extract(Money::cents($r->refund_total), $r->tax_rate !== null ? (float) $r->tax_rate : null);
        }
        ksort($days);

        $total = $blank();
        $rows = [];
        foreach ($days as $d => $v) {
            foreach ($v as $k => $x) {
                $total[$k] += $x;
            }
            $rows[] = ['day' => $d] + $this->taxRow($v);
        }

        return response()->json(['from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => $this->taxRow($total)]);
    }

    private function taxRow(array $v): array
    {
        $netTax = $v['tax'] - $v['tax_returned'];
        $netSales = $v['sales'] - $v['returns'];

        return [
            'sales' => Money::fmt($v['sales']), 'returns' => Money::fmt($v['returns']), 'net_sales' => Money::fmt($netSales),
            'tax' => Money::fmt($v['tax']), 'tax_returned' => Money::fmt($v['tax_returned']), 'net_tax' => Money::fmt($netTax),
            'net_sales_excl_tax' => Money::fmt($netSales - $netTax),
        ];
    }

    /** المديونيات: اللي لينا عند العملاء واللي علينا للموردين */
    public function debts(Request $request): JsonResponse
    {
        abort_unless($this->reports->financial($request->user()), 403, 'ليس لديك صلاحية على البيانات المالية.');

        $limit = min((int) $request->query('limit', 50), 200);

        $customers = Customer::where('balance', '>', 0)->orderByDesc('balance')->limit($limit)->get();
        $suppliers = Supplier::where('balance', '>', 0)->orderByDesc('balance')->limit($limit)->get();
        $receivable = Money::cents(Customer::where('balance', '>', 0)->sum('balance'));
        $payable = Money::cents(Supplier::where('balance', '>', 0)->sum('balance'));

        return response()->json([
            'receivable_total' => Money::fmt($receivable),
            'payable_total' => Money::fmt($payable),
            'net_position' => Money::fmt($receivable - $payable),
            'customers' => $customers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone,
                'balance' => Money::fmt(Money::cents($c->balance)), 'credit_limit' => Money::fmt(Money::cents($c->credit_limit))])->values(),
            'suppliers' => $suppliers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'phone' => $s->phone,
                'balance' => Money::fmt(Money::cents($s->balance))])->values(),
        ]);
    }

    /** مصروفات الفترة المسموحة للمستخدم (المصروف العام لمن يرى كل الفروع) */
    private function expenseQuery($user, string $from, string $to, $branchId)
    {
        $q = Expense::query()->where('expenses.spent_on', '>=', $from)->where('expenses.spent_on', '<=', $to);

        if ($branchId) {
            $this->reports->branchIds($user, (int) $branchId);

            return $q->where('expenses.branch_id', $branchId);
        }

        $ids = $this->reports->branchIds($user, null);
        $all = $user->is_owner || $user->can('sales.view_all_branches');

        return $q->where(function ($w) use ($ids, $all) {
            $w->whereIn('expenses.branch_id', $ids);
            if ($all) {
                $w->orWhereNull('expenses.branch_id');
            }
        });
    }
}

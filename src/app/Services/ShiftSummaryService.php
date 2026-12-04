<?php

namespace App\Services;

use App\Models\Shift;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** تقرير الوردية الكامل: مبيعات، خصومات، مرتجعات، مصروفات، تحصيلات، الدرج، الربح */
class ShiftSummaryService
{
    private const METHODS = ['cash', 'card', 'wallet', 'transfer', 'credit'];

    public function build(Shift $shift, bool $withProfit): array
    {
        $id = $shift->id;
        $f = fn (int $c) => Money::fmt($c);
        $sum = fn ($rows, string $col) => (int) $rows->sum(fn ($r) => Money::cents($r->$col));

        // ---------- المبيعات ----------
        $sales = DB::table('sales')->where('shift_id', $id)->orderBy('id')->get();
        $done = $sales->where('status', 'completed')->values();
        $voided = $sales->where('status', '!=', 'completed')->values();
        $doneIds = $done->pluck('id')->all();

        $gross = $sum($done, 'subtotal');
        $discount = $sum($done, 'discount_total');
        $total = $sum($done, 'total');
        $change = $sum($done, 'change_due');
        $invoices = $done->count();

        $items = $doneIds ? DB::table('sale_items')->whereIn('sale_id', $doneIds)->get() : collect();
        $qtySold = (int) $items->sum('quantity');
        $cost = (int) $items->sum(fn ($i) => (int) round($i->quantity * Money::cents($i->unit_cost)));

        $discounted = $done->filter(fn ($s) => Money::cents($s->discount_total) > 0);
        $maxDiscount = $discounted->isEmpty() ? 0 : $discounted->max(fn ($s) => Money::cents($s->discount_total));

        // ---------- طرق الدفع ----------
        $pay = array_fill_keys(self::METHODS, ['amount' => 0, 'count' => 0]);
        $payRows = $doneIds ? DB::table('sale_payments')->whereIn('sale_id', $doneIds)->get() : collect();
        foreach ($payRows as $p) {
            $m = in_array($p->method, self::METHODS, true) ? $p->method : 'other';
            $pay[$m] ??= ['amount' => 0, 'count' => 0];
            $pay[$m]['amount'] += Money::cents($p->amount);
            $pay[$m]['count']++;
        }
        $cashSales = $pay['cash']['amount'];
        $methodsBySale = $payRows->groupBy('sale_id')->map(fn ($g) => $g->pluck('method')->unique()->values()->all());

        // ---------- المرتجعات ----------
        $returns = DB::table('sale_returns')->where('shift_id', $id)->orderBy('id')->get();
        $returnsTotal = $sum($returns, 'refund_total');
        $retIds = $returns->pluck('id')->all();
        $retItems = $retIds ? DB::table('sale_return_items as ri')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->whereIn('ri.return_id', $retIds)->get(['ri.quantity', 'ri.amount', 'ri.variant_id', 'si.unit_cost']) : collect();
        $retQty = (int) $retItems->sum('quantity');
        $retCost = (int) $retItems->sum(fn ($r) => (int) round($r->quantity * Money::cents($r->unit_cost)));
        $retByMethod = [];
        foreach ($returns as $r) {
            $retByMethod[$r->refund_method] = ($retByMethod[$r->refund_method] ?? 0) + Money::cents($r->refund_total);
        }
        $cashRefunds = $retByMethod['cash'] ?? 0;
        $saleNumbers = $returns->isEmpty() ? collect() : DB::table('sales')->whereIn('id', $returns->pluck('sale_id'))->pluck('number', 'id');

        // ---------- المصروفات (اللي اتدفعت من درج الوردية) ----------
        $expenses = DB::table('expenses as e')
            ->leftJoin('expense_categories as c', 'c.id', '=', 'e.category_id')
            ->where('e.shift_id', $id)->whereNull('e.deleted_at')
            ->orderBy('e.id')->get(['e.id', 'e.amount', 'e.method', 'e.description', 'e.created_at', 'c.name as category']);
        $expensesTotal = $sum($expenses, 'amount');
        $expByCat = [];
        foreach ($expenses as $e) {
            $k = $e->category ?: 'بدون تصنيف';
            $expByCat[$k] = ($expByCat[$k] ?? 0) + Money::cents($e->amount);
        }

        // ---------- تحصيل ديون العملاء ----------
        $coll = DB::table('customer_transactions as t')
            ->join('customers as cu', 'cu.id', '=', 't.customer_id')
            ->where('t.shift_id', $id)->where('t.type', 'payment')
            ->orderBy('t.id')->get(['t.amount', 't.method', 't.created_at', 'cu.name as customer']);
        $collected = $coll->sum(fn ($r) => -Money::cents($r->amount));
        $collCash = $coll->where('method', 'cash')->sum(fn ($r) => -Money::cents($r->amount));

        // ---------- الدرج ----------
        $opening = Money::cents($shift->opening_cash);
        // الاستبدالات اللي اتعملت في الوردية دي (حتى على فواتير من ورديات قديمة)
        $exchanges = \App\Models\SaleExchange::with('sale:id,number,shift_id,created_at')->where('shift_id', $shift->id)->orderBy('id')->get();
        $exCash = $exchanges->where('method', 'cash')->sum(fn ($x) => Money::cents($x->difference));
        $expected = $opening + $cashSales - $change - $cashRefunds + $collCash - $expensesTotal + $exCash;

        // ---------- ضريبة القيمة المضافة (الأسعار شاملة الضريبة) ----------
        $taxCollected = $sum($done, 'tax_total');
        $rates = $returns->isEmpty() ? collect() : DB::table('sales')->whereIn('id', $returns->pluck('sale_id')->unique())->pluck('tax_rate', 'id');
        $taxReturned = (int) $returns->sum(fn ($r) => \App\Support\Tax::extract(Money::cents($r->refund_total), isset($rates[$r->sale_id]) ? (float) $rates[$r->sale_id] : null));

        // ---------- الصافي والربح ----------
        $netSales = $total - $returnsTotal;
        $out = [
            'shift' => $this->head($shift),
            'sales' => [
                'invoices' => $invoices,
                'items_qty' => $qtySold,
                'gross' => $f($gross),
                'discounts' => $f($discount),
                'total' => $f($total),
                'avg_invoice' => $f($invoices ? intdiv($total, $invoices) : 0),
                'avg_items' => $invoices ? round($qtySold / $invoices, 1) : 0,
            ],
            'discounts' => [
                'total' => $f($discount),
                'invoices' => $discounted->count(),
                'percent_of_gross' => $gross ? round($discount * 100 / $gross, 1) : 0,
                'max_invoice' => $f($maxDiscount),
            ],
            'voided' => [
                'count' => $voided->count(),
                'total' => $f($sum($voided, 'total')),
                'list' => $voided->map(fn ($s) => [
                    'number' => $s->number, 'total' => $s->total, 'reason' => $s->void_reason, 'at' => $this->iso($s->voided_at),
                ])->values(),
            ],
            'payments' => collect($pay)->map(fn ($v) => ['amount' => $f($v['amount']), 'count' => $v['count']]),
            'returns' => [
                'count' => $returns->count(),
                'items_qty' => $retQty,
                'total' => $f($returnsTotal),
                'by_method' => collect($retByMethod)->map(fn ($v) => $f($v)),
                'list' => $returns->map(fn ($r) => [
                    'number' => $r->number, 'sale_number' => $saleNumbers[$r->sale_id] ?? null,
                    'total' => $r->refund_total, 'method' => $r->refund_method, 'reason' => $r->reason, 'at' => $this->iso($r->created_at),
                ])->values(),
            ],
            'expenses' => [
                'count' => $expenses->count(),
                'total' => $f($expensesTotal),
                'by_category' => collect($expByCat)->map(fn ($v, $k) => ['name' => $k, 'amount' => $f($v)])->values(),
                'list' => $expenses->map(fn ($e) => [
                    'category' => $e->category, 'description' => $e->description, 'amount' => $e->amount, 'at' => $this->iso($e->created_at),
                ])->values(),
            ],
            'collections' => [
                'count' => $coll->count(),
                'total' => $f($collected),
                'cash' => $f($collCash),
                'list' => $coll->map(fn ($r) => [
                    'customer' => $r->customer, 'amount' => Money::fmt(-Money::cents($r->amount)), 'method' => $r->method, 'at' => $this->iso($r->created_at),
                ])->values(),
            ],
            'exchanges' => [
                'count' => $exchanges->count(),
                'difference' => $f($exchanges->sum(fn ($x) => Money::cents($x->difference))),
                'list' => $exchanges->map(fn ($x) => [
                    'number' => $x->number, 'sale' => $x->sale?->number, 'sale_date' => $this->iso($x->sale?->created_at),
                    'sale_shift_id' => $x->sale?->shift_id, 'difference' => $x->difference, 'method' => $x->method, 'at' => $this->iso($x->created_at),
                ])->values(),
            ],
            'drawer' => [
                'opening' => $f($opening),
                'cash_sales' => $f($cashSales),
                'change_given' => $f($change),
                'cash_refunds' => $f($cashRefunds),
                'collections_cash' => $f($collCash),
                'expenses' => $f($expensesTotal),
                'exchanges_cash' => $f($exCash),
                'expected' => $f($expected),
                'closing' => $shift->status === 'closed' ? $shift->closing_cash : null,
                'difference' => $shift->status === 'closed' ? $shift->difference : null,
            ],
            'net' => [
                'sales_total' => $f($total),
                'returns' => $f($returnsTotal),
                'net_sales' => $f($netSales),
                'expenses' => $f($expensesTotal),
                'net_after_expenses' => $f($netSales - $expensesTotal),
            ],
            'tax' => [
                'collected' => $f($taxCollected),
                'returned' => $f($taxReturned),
                'net' => $f($taxCollected - $taxReturned),
                'sales_excl_tax' => $f($netSales - ($taxCollected - $taxReturned)),
            ],
            'profit' => null,
            'hourly' => $this->hourly($done),
            'top_products' => $this->topProducts($doneIds),
            'items_sold' => $this->itemsSold($doneIds, $retItems),
            'invoices' => $done->merge($voided)->sortBy('id')->map(fn ($s) => [
                'number' => $s->number, 'at' => $this->iso($s->created_at), 'status' => $s->status,
                'total' => $s->total, 'discount' => $s->discount_total,
                'methods' => $methodsBySale[$s->id] ?? [],
            ])->values(),
        ];

        if ($withProfit) {
            $revenue = $netSales;
            $cogs = $cost - $retCost;
            $out['profit'] = [
                'cogs' => $f($cogs),
                'gross_profit' => $f($revenue - $cogs),
                'net_profit' => $f($revenue - $cogs - $expensesTotal),
                'margin_percent' => $revenue > 0 ? round(($revenue - $cogs) * 100 / $revenue, 1) : 0,
            ];
        }

        return $out;
    }

    private function iso($v): ?string
    {
        return $v ? Carbon::parse($v)->toIso8601String() : null;
    }

    private function head(Shift $s): array
    {
        $end = $s->closed_at ?: now();

        return [
            'id' => $s->id,
            'status' => $s->status,
            'branch' => DB::table('branches')->where('id', $s->branch_id)->value('name'),
            'cashier' => DB::table('users')->where('id', $s->user_id)->value('name'),
            'closed_by' => $s->closed_by ? DB::table('users')->where('id', $s->closed_by)->value('name') : null,
            'opened_at' => $this->iso($s->opened_at),
            'closed_at' => $this->iso($s->closed_at),
            'duration_minutes' => (int) Carbon::parse($s->opened_at)->diffInMinutes(Carbon::parse($end)),
            'note' => $s->note,
        ];
    }

    private function hourly($done): array
    {
        $tz = Tenant::query()->whereKey(app(CurrentTenant::class)->id())->value('timezone') ?: config('app.timezone');
        $by = [];
        foreach ($done as $s) {
            $h = (int) Carbon::parse($s->created_at)->setTimezone($tz)->format('G');
            $by[$h] ??= ['hour' => $h, 'invoices' => 0, 'cents' => 0];
            $by[$h]['invoices']++;
            $by[$h]['cents'] += Money::cents($s->total);
        }
        ksort($by);

        return collect($by)->map(fn ($v) => ['hour' => $v['hour'], 'invoices' => $v['invoices'], 'sales' => Money::fmt($v['cents'])])->values()->all();
    }

    /** كل الأصناف (موديل + مقاس + لون) اللي اتباعت في الوردية، مع مرتجع نفس الصنف في الوردية */
    private function itemsSold(array $saleIds, $retItems): array
    {
        if (! $saleIds) {
            return [];
        }
        $returned = $retItems->groupBy('variant_id')->map(fn ($g) => (int) $g->sum('quantity'));

        return DB::table('sale_items as si')
            ->join('product_variants as pv', 'pv.id', '=', 'si.variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('sizes as sz', 'sz.id', '=', 'pv.size_id')
            ->leftJoin('colors as co', 'co.id', '=', 'pv.color_id')
            ->whereIn('si.sale_id', $saleIds)
            ->groupBy('si.variant_id', 'p.name', 'sz.name', 'co.name', 'pv.sku')
            ->orderBy('p.name')->orderBy('pv.sku')
            ->get([
                DB::raw('si.variant_id as variant_id'), DB::raw('p.name as name'), DB::raw('sz.name as size'), DB::raw('co.name as color'),
                DB::raw('pv.sku as sku'), DB::raw('sum(si.quantity) as qty'), DB::raw('sum(si.line_total) as total'),
            ])
            ->map(fn ($r) => [
                'name' => $r->name, 'size' => $r->size, 'color' => $r->color, 'sku' => $r->sku,
                'qty' => (int) $r->qty, 'returned' => (int) ($returned[$r->variant_id] ?? 0), 'total' => Money::fmt(Money::cents($r->total)),
            ])->all();
    }

    private function topProducts(array $saleIds): array
    {
        if (! $saleIds) {
            return [];
        }

        return DB::table('sale_items as si')
            ->join('product_variants as pv', 'pv.id', '=', 'si.variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->whereIn('si.sale_id', $saleIds)
            ->groupBy('p.id', 'p.name')
            ->orderByRaw('sum(si.quantity) desc')
            ->limit(5)
            ->get([DB::raw('p.name as name'), DB::raw('sum(si.quantity) as qty'), DB::raw('sum(si.line_total) as total')])
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty, 'total' => Money::fmt(Money::cents($r->total))])
            ->all();
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Services\ReportService;
use App\Support\Csv;
use App\Support\LocationAccess;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** تصدير CSV (بيفتح في Excel بالعربي). التكلفة والأرصدة المالية للي معاه reports.financial بس. */
class ExportController extends Controller
{
    public function __construct(private ReportService $reports)
    {
    }

    public function download(Request $request, string $type)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $tz = $this->reports->timezone();
        $today = Carbon::now($tz)->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        $financial = $this->reports->financial($user);

        return match ($type) {
            'sales' => $this->sales($user, $from, $to, $data['branch_id'] ?? null, $tz),
            'sale_items' => $this->saleItems($user, $from, $to, $data['branch_id'] ?? null, $tz, $financial),
            'products' => $this->products($user, $financial),
            'stock' => $this->stock($user, $financial),
            'customers' => $this->customers($financial),
            'suppliers' => $this->suppliers($financial),
            'expenses' => $this->expenses($user, $from, $to, $data['branch_id'] ?? null),
            default => abort(404),
        };
    }

    private function fmt($v): string
    {
        return Money::fmt(Money::cents($v));
    }

    private function local($utc, string $tz): string
    {
        return Carbon::parse($utc, 'UTC')->setTimezone($tz)->format('Y-m-d H:i');
    }

    private function sales($user, string $from, string $to, $branchId, string $tz)
    {
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $branchId ? (int) $branchId : null);

        $q = DB::table('sales as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.tenant_id', $this->reports->tenantId())
            ->where('s.created_at', '>=', $start->toDateTimeString())->where('s.created_at', '<', $end->toDateTimeString())
            ->whereIn('s.branch_id', $ids)->orderBy('s.id')
            ->select('s.number', 's.created_at', 'b.name as branch', 'u.name as cashier', 'c.name as customer', 's.status', 's.subtotal', 's.discount_total', 's.total', 's.paid_total', 's.change_due');

        $rows = (function () use ($q, $tz) {
            foreach ($q->cursor() as $r) {
                yield [$r->number, $this->local($r->created_at, $tz), $r->branch, $r->cashier, $r->customer, $r->status,
                    $this->fmt($r->subtotal), $this->fmt($r->discount_total), $this->fmt($r->total), $this->fmt($r->paid_total), $this->fmt($r->change_due)];
            }
        })();

        return Csv::download("sales-$from-$to.csv",
            ['number', 'date', 'branch', 'cashier', 'customer', 'status', 'subtotal', 'discount', 'total', 'paid', 'change'], $rows);
    }

    private function saleItems($user, string $from, string $to, $branchId, string $tz, bool $financial)
    {
        [$start, $end] = $this->reports->window($from, $to);
        $ids = $this->reports->branchIds($user, $branchId ? (int) $branchId : null);

        $q = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')->join('product_variants as v', 'v.id', '=', 'si.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')
            ->leftJoin('colors as k', 'k.id', '=', 'v.color_id')->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->where('s.tenant_id', $this->reports->tenantId())
            ->where('s.created_at', '>=', $start->toDateTimeString())->where('s.created_at', '<', $end->toDateTimeString())
            ->whereIn('s.branch_id', $ids)->orderBy('si.id')
            ->select('s.number', 's.created_at', 's.status', 'b.name as branch', 'p.code', 'p.name', 'z.name as size', 'k.name as color',
                'v.barcode', 'si.quantity', 'si.returned_quantity', 'si.unit_price', 'si.discount', 'si.line_total', 'si.unit_cost');

        $headers = ['sale', 'date', 'status', 'branch', 'product_code', 'product', 'size', 'color', 'barcode', 'quantity', 'returned', 'unit_price', 'discount', 'line_total'];
        if ($financial) {
            $headers[] = 'unit_cost';
        }

        $rows = (function () use ($q, $tz, $financial) {
            foreach ($q->cursor() as $r) {
                $row = [$r->number, $this->local($r->created_at, $tz), $r->status, $r->branch, $r->code, $r->name, $r->size, $r->color, $r->barcode,
                    $r->quantity, $r->returned_quantity, $this->fmt($r->unit_price), $this->fmt($r->discount), $this->fmt($r->line_total)];
                if ($financial) {
                    $row[] = $r->unit_cost === null ? '' : $this->fmt($r->unit_cost);
                }
                yield $row;
            }
        })();

        return Csv::download("sale-items-$from-$to.csv", $headers, $rows);
    }

    private function allowedLocationsSql($user): string
    {
        if ($user->is_owner) {
            return '1=1';
        }
        $ids = LocationAccess::ids($user);
        $b = implode(',', array_map('intval', $ids['branch'])) ?: '0';
        $w = implode(',', array_map('intval', $ids['warehouse'])) ?: '0';

        return "((sl.location_type = 'branch' and sl.location_id in ($b)) or (sl.location_type = 'warehouse' and sl.location_id in ($w)))";
    }

    private function products($user, bool $financial)
    {
        $tid = $this->reports->tenantId();
        $allowed = $this->allowedLocationsSql($user);

        $q = DB::table('product_variants as v')
            ->join('products as p', 'p.id', '=', 'v.product_id')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('sizes as z', 'z.id', '=', 'v.size_id')->leftJoin('colors as k', 'k.id', '=', 'v.color_id')
            ->where('v.tenant_id', $tid)->whereNull('v.deleted_at')->whereNull('p.deleted_at')
            ->orderBy('p.code')->orderBy('v.id')
            ->select('p.code', 'p.name', 'c.name as category', 'z.name as size', 'k.name as color', 'v.sku', 'v.barcode', 'v.is_active',
                DB::raw('coalesce(v.sale_price, p.sale_price) as sale_price'), DB::raw('coalesce(v.cost_price, p.cost_price) as cost_price'),
                DB::raw("(select coalesce(sum(sl.quantity), 0) from stock_levels sl where sl.variant_id = v.id and sl.tenant_id = $tid and $allowed) as stock"));

        $headers = ['code', 'name', 'category', 'size', 'color', 'sku', 'barcode', 'sale_price'];
        if ($financial) {
            $headers[] = 'cost_price';
        }
        array_push($headers, 'active', 'stock');

        $rows = (function () use ($q, $financial) {
            foreach ($q->cursor() as $r) {
                $row = [$r->code, $r->name, $r->category, $r->size, $r->color, $r->sku, $r->barcode, $this->fmt($r->sale_price)];
                if ($financial) {
                    $row[] = $this->fmt($r->cost_price);
                }
                $row[] = $r->is_active ? 1 : 0;
                $row[] = (int) $r->stock;
                yield $row;
            }
        })();

        return Csv::download('products-' . date('Y-m-d') . '.csv', $headers, $rows);
    }

    private function stock($user, bool $financial)
    {
        $names = LocationAccess::names();
        $query = StockLevel::query()->with('variant.product', 'variant.size', 'variant.color')->where('quantity', '!=', 0);
        LocationAccess::scope($query, $user);

        $headers = ['location_type', 'location', 'product_code', 'product', 'size', 'color', 'barcode', 'quantity'];
        if ($financial) {
            array_push($headers, 'unit_cost', 'value');
        }

        $rows = (function () use ($query, $names, $financial) {
            foreach ($query->orderBy('location_type')->orderBy('location_id')->orderBy('variant_id')->lazy(500) as $l) {
                $v = $l->variant;
                $row = [$l->location_type, $names[$l->location_type][$l->location_id] ?? '', $v?->product?->code, $v?->product?->name,
                    $v?->size?->name, $v?->color?->name, $v?->barcode, $l->quantity];
                if ($financial) {
                    $cost = Money::cents($v?->effectiveCostPrice($v->product) ?? 0);
                    $row[] = Money::fmt($cost);
                    $row[] = Money::fmt($cost * $l->quantity);
                }
                yield $row;
            }
        })();

        return Csv::download('stock-' . date('Y-m-d') . '.csv', $headers, $rows);
    }

    private function customers(bool $financial)
    {
        abort_unless($financial, 403, 'ليس لديك صلاحية على البيانات المالية.');

        $rows = (function () {
            foreach (Customer::orderBy("name")->orderBy("id")->lazy(500) as $c) {
                yield [$c->name, $c->phone, $c->email, $this->fmt($c->credit_limit), $this->fmt($c->balance), $c->is_active ? 1 : 0];
            }
        })();

        return Csv::download('customers-' . date('Y-m-d') . '.csv', ['name', 'phone', 'email', 'credit_limit', 'balance', 'active'], $rows);
    }

    private function suppliers(bool $financial)
    {
        abort_unless($financial, 403, 'ليس لديك صلاحية على البيانات المالية.');

        $rows = (function () {
            foreach (Supplier::orderBy("name")->orderBy("id")->lazy(500) as $s) {
                yield [$s->name, $s->phone, $s->email, $this->fmt($s->balance), $s->is_active ? 1 : 0];
            }
        })();

        return Csv::download('suppliers-' . date('Y-m-d') . '.csv', ['name', 'phone', 'email', 'balance_owed', 'active'], $rows);
    }

    private function expenses($user, string $from, string $to, $branchId)
    {
        $this->reports->window($from, $to);
        $q = Expense::query()->with('category:id,name')->where('spent_on', '>=', $from)->where('spent_on', '<=', $to);

        if ($branchId) {
            $this->reports->branchIds($user, (int) $branchId);
            $q->where('branch_id', $branchId);
        } else {
            $ids = $this->reports->branchIds($user, null);
            $all = $user->is_owner || $user->can('sales.view_all_branches');
            $q->where(function ($w) use ($ids, $all) {
                $w->whereIn('branch_id', $ids);
                if ($all) {
                    $w->orWhereNull('branch_id');
                }
            });
        }

        $branches = Branch::withTrashed()->pluck('name', 'id')->all();
        $rows = (function () use ($q, $branches) {
            foreach ($q->orderBy('spent_on')->orderBy('id')->lazy(500) as $e) {
                yield [$e->spent_on?->toDateString(), $e->category?->name, $e->branch_id ? ($branches[$e->branch_id] ?? '') : 'general',
                    $this->fmt($e->amount), $e->method, $e->shift_id ? 1 : 0, $e->description, $e->reference];
            }
        })();

        return Csv::download("expenses-$from-$to.csv", ['date', 'category', 'branch', 'amount', 'method', 'from_drawer', 'description', 'reference'], $rows);
    }
}

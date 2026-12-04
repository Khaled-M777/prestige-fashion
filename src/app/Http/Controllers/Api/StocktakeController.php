<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Stocktake;
use App\Models\StocktakeItem;
use App\Services\ReportService;
use App\Services\StockService;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\Money;
use App\Support\StockLocation;
use App\Support\StockPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * الجرد: نبدأ جرد لموقع (بياخد قايمة الأصناف اللي ليها رصيد)، نعدّ الأصناف (بالمسح أو بالكمية)،
 * نشوف الفروقات، وبعدين نعتمد. كل صنف بيتقارن المعدود بتاعه برصيد النظام في لحظة العدّ،
 * والاعتماد بيطبق الفرق ده بس كحركة تسوية، فالمبيعات اللي بعد العدّ مابتتلغبطش.
 */
class StocktakeController extends Controller
{
    public function __construct(private StockService $stock, private ReportService $reports)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'applied', 'cancelled'])],
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
        ]);

        $q = Stocktake::query();
        LocationAccess::scope($q, $request->user());
        foreach (['status', 'location_type', 'location_id'] as $f) {
            if (! empty($data[$f])) {
                $q->where($f, $data[$f]);
            }
        }

        $page = $q->orderByDesc('id')->paginate(30);
        $names = LocationAccess::names();

        return response()->json([
            'data' => $page->getCollection()->map(fn ($s) => $this->head($s, $names))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'location.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['required', 'integer'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tid)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $location = StockLocation::make($data['location']['type'], $data['location']['id']);
        $location->activeModel();
        $location->assertAccess($request->user());

        $stocktake = DB::transaction(function () use ($data, $location, $request, $tid) {
            abort_if(Stocktake::where('status', 'open')->where('location_type', $location->type)->where('location_id', $location->id)->lockForUpdate()->exists(),
                422, 'يوجد جرد مفتوح بالفعل لهذا الموقع. اعتمده أو ألغه أولاً.');

            $st = Stocktake::create([
                'number' => 'ST-' . str_pad((string) Counter::next($tid, 'stocktake'), 6, '0', STR_PAD_LEFT),
                'location_type' => $location->type, 'location_id' => $location->id,
                'category_id' => $data['category_id'] ?? null, 'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $levels = DB::table('stock_levels as sl')->join('product_variants as v', 'v.id', '=', 'sl.variant_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('sl.tenant_id', $tid)->where('sl.location_type', $location->type)->where('sl.location_id', $location->id)
                ->where('sl.quantity', '!=', 0)->whereNull('v.deleted_at')
                ->when(! empty($data['category_id']), fn ($q) => $q->where('p.category_id', $data['category_id']))
                ->select('sl.variant_id', 'sl.quantity')->get();

            foreach ($levels->chunk(500) as $chunk) {
                DB::table('stocktake_items')->insert($chunk->map(fn ($l) => [
                    'tenant_id' => $tid, 'stocktake_id' => $st->id, 'variant_id' => $l->variant_id,
                    'snapshot_quantity' => $l->quantity, 'created_at' => now(), 'updated_at' => now(),
                ])->all());
            }

            return $st;
        });

        return response()->json($this->head($stocktake->fresh(), LocationAccess::names()) + ['items_count' => $stocktake->items()->count()], 201);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $st = $this->visible($request, $id);

        $request->validate([
            'only' => ['nullable', Rule::in(['uncounted', 'differences', 'counted'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $q = StocktakeItem::where('stocktake_id', $st->id)->with('variant.product', 'variant.size', 'variant.color');
        match ($request->query('only')) {
            'uncounted' => $q->whereNull('counted_quantity'),
            'counted' => $q->whereNotNull('counted_quantity'),
            'differences' => $q->whereNotNull('counted_quantity')->whereColumn('counted_quantity', '!=', 'snapshot_quantity'),
            default => null,
        };
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%' . $search . '%';
            $q->whereHas('variant', fn ($v) => $v->where('barcode', 'like', $like)->orWhere('sku', 'like', $like)
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like)->orWhere('code', 'like', $like)));
        }

        $page = $q->orderBy('id')->paginate((int) $request->query('per_page', 200));
        $financial = $this->reports->financial($request->user());

        return response()->json($this->head($st, LocationAccess::names()) + [
            'summary' => $this->summary($st, $financial),
            'items' => $page->getCollection()->map(function ($i) use ($st) {
                $diff = $st->status === 'applied'
                    ? $i->adjustment
                    : ($i->counted_quantity === null ? null : $i->counted_quantity - $i->snapshot_quantity);

                return [
                    'variant' => StockPresenter::variant($i->variant),
                    'system_quantity' => $i->snapshot_quantity,
                    'counted_quantity' => $i->counted_quantity,
                    'difference' => $diff,
                ];
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** تسجيل العد: mode=set (الكمية المعدودة) أو mode=add (يزود على اللي اتعد، مناسب للمسح واحدة واحدة) */
    public function count(Request $request, $id): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'mode' => ['nullable', Rule::in(['set', 'add'])],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
        ]);
        $mode = $data['mode'] ?? 'set';
        $user = $request->user();

        DB::transaction(function () use ($id, $request, $data, $mode, $user) {
            $st = Stocktake::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertAccess($request, $st);
            abort_unless($st->status === 'open', 422, 'الجرد غير مفتوح.');
            $location = StockLocation::make($st->location_type, $st->location_id);

            foreach ($data['items'] as $row) {
                $item = StocktakeItem::where('stocktake_id', $st->id)->where('variant_id', $row['variant_id'])->first();
                if (! $item) {
                    $item = StocktakeItem::create([
                        'stocktake_id' => $st->id, 'variant_id' => $row['variant_id'],
                        'snapshot_quantity' => $this->stock->quantity($location, $row['variant_id']),
                    ]);
                }
                $counted = $mode === 'add' ? ($item->counted_quantity ?? 0) + $row['quantity'] : $row['quantity'];
                abort_if($counted > 1000000, 422, 'الكمية كبيرة جداً.');

                // خط الأساس = رصيد النظام لحظة العدّ (في وضع add بيتثبت عند أول مسح للصنف)
                $baseline = ($mode === 'set' || $item->counted_quantity === null)
                    ? $this->stock->quantity($location, $row['variant_id']) : $item->snapshot_quantity;

                $item->update(['snapshot_quantity' => $baseline, 'counted_quantity' => $counted, 'counted_by' => $user->id, 'counted_at' => now()]);
            }
        });

        return response()->json(['summary' => $this->summary(Stocktake::findOrFail($id), $this->reports->financial($user))]);
    }

    /** اعتماد الجرد وتطبيق الفروقات. uncounted=zero يعتبر غير المعدود صفر (جرد شامل). */
    public function apply(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['uncounted' => ['nullable', Rule::in(['ignore', 'zero'])]]);
        $uncounted = $data['uncounted'] ?? 'ignore';
        $user = $request->user();

        $result = DB::transaction(function () use ($id, $request, $uncounted, $user) {
            $st = Stocktake::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertAccess($request, $st);
            abort_unless($st->status === 'open', 422, 'الجرد غير مفتوح.');
            $location = StockLocation::make($st->location_type, $st->location_id);

            $items = StocktakeItem::where('stocktake_id', $st->id)->orderBy('variant_id')->lockForUpdate()->get();
            $short = 0;
            $over = 0;
            $lines = 0;

            foreach ($items as $item) {
                $counted = $item->counted_quantity;
                if ($counted === null) {
                    if ($uncounted !== 'zero') {
                        continue;
                    }
                    // غير معدود وبنعتبره صفر: بنقارنه برصيد النظام الحالي
                    $counted = 0;
                    $item->snapshot_quantity = $this->stock->quantity($location, $item->variant_id);
                }

                $delta = $counted - $item->snapshot_quantity;
                $item->update(['snapshot_quantity' => $item->snapshot_quantity, 'counted_quantity' => $counted, 'adjustment' => $delta]);
                if ($delta === 0) {
                    continue;
                }

                // الجرد الفعلي هو المرجع: ما بنرفضش لو الرصيد هيبقى سالب بسبب مبيعات أثناء الجرد
                $this->stock->change($location, $item->variant_id, $delta, 'stocktake', $user->id, $st->number, 'stocktake', $st->id, true);
                $delta < 0 ? $short += -$delta : $over += $delta;
                $lines++;
            }

            $st->update(['status' => 'applied', 'applied_by' => $user->id, 'applied_at' => now()]);
            Audit::log('stocktake_applied', $st, [], ['lines_adjusted' => $lines, 'units_short' => $short, 'units_over' => $over, 'uncounted' => $uncounted]);

            return compact('lines', 'short', 'over');
        });

        return response()->json([
            'status' => 'applied', 'lines_adjusted' => $result['lines'],
            'units_short' => $result['short'], 'units_over' => $result['over'],
        ]);
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        DB::transaction(function () use ($id, $request) {
            $st = Stocktake::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->assertAccess($request, $st);
            abort_unless($st->status === 'open', 422, 'الجرد غير مفتوح.');
            $st->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        });

        return response()->json(['status' => 'cancelled']);
    }

    private function visible(Request $request, $id): Stocktake
    {
        $st = Stocktake::findOrFail($id);
        $this->assertAccess($request, $st);

        return $st;
    }

    private function assertAccess(Request $request, Stocktake $st): void
    {
        StockLocation::make($st->location_type, $st->location_id)->assertAccess($request->user());
    }

    private function head(Stocktake $s, array $names): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'note' => $s->note,
            'location' => StockPresenter::location($s->location_type, $s->location_id, $names),
            'category_id' => $s->category_id,
            'created_at' => $s->created_at, 'applied_at' => $s->applied_at,
        ];
    }

    private function summary(Stocktake $st, bool $financial): array
    {
        $rows = DB::table('stocktake_items as i')->join('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('i.stocktake_id', $st->id)->get([
                'i.snapshot_quantity as s', 'i.counted_quantity as c', 'i.adjustment as a',
                DB::raw('coalesce(v.cost_price, p.cost_price, 0) as cost'),
            ]);

        $applied = $st->status === 'applied';
        $short = $over = $shortValue = $overValue = $counted = 0;
        foreach ($rows as $r) {
            if ($r->c !== null) {
                $counted++;
            }
            $d = $applied ? $r->a : ($r->c === null ? null : $r->c - $r->s);
            if ($d === null || $d === 0) {
                continue;
            }
            if ($d < 0) {
                $short += -$d;
                $shortValue += -$d * Money::cents($r->cost);
            } else {
                $over += $d;
                $overValue += $d * Money::cents($r->cost);
            }
        }

        $out = [
            'items' => $rows->count(), 'counted' => $counted, 'uncounted' => $rows->count() - $counted,
            'units_short' => $short, 'units_over' => $over,
        ];
        if ($financial) {
            $out['value_short'] = Money::fmt($shortValue);
            $out['value_over'] = Money::fmt($overValue);
        }

        return $out;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Defect;
use App\Services\DefectService;
use App\Services\ReportService;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\Money;
use App\Support\StockLocation;
use App\Support\StockPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** الديفوهات (القطع البايظة): تسجيل، إرجاع للمصنع، إعدام، أو رجوع للرف بعد التصليح */
class DefectController extends Controller
{
    public function __construct(private DefectService $defects)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(Defect::STATUSES)],
            'location_type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $fin = app(ReportService::class)->financial($request->user());

        $base = Defect::query();
        LocationAccess::scope($base, $request->user());
        if (! empty($data['location_type'])) {
            $base->where('location_type', $data['location_type'])->when(! empty($data['location_id']), fn ($q) => $q->where('location_id', $data['location_id']));
        }

        $pending = (clone $base)->where('status', 'pending');
        $summary = ['pending_units' => (int) (clone $pending)->sum('quantity'), 'pending_count' => (clone $pending)->count()];
        if ($fin) {
            $summary['pending_cost'] = Money::fmt(Money::cents((clone $pending)->selectRaw('coalesce(sum(quantity * unit_cost), 0) as v')->value('v')));
        }

        $page = (clone $base)->with('variant.product', 'variant.size', 'variant.color', 'supplier:id,name', 'user:id,name')
            ->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('id')
            ->paginate($data['per_page'] ?? 50);
        $names = LocationAccess::names();

        return response()->json([
            'summary' => $summary,
            'data' => $page->getCollection()->map(fn (Defect $d) => [
                'id' => $d->id,
                'number' => $d->number,
                'location' => StockPresenter::location($d->location_type, $d->location_id, $names),
                'variant' => StockPresenter::variant($d->variant),
                'quantity' => $d->quantity,
                'unit_cost' => $fin ? $d->unit_cost : null,
                'source' => $d->source,
                'status' => $d->status,
                'supplier' => $d->supplier?->only(['id', 'name']),
                'supplier_credited' => $d->supplier_credited,
                'note' => $d->note,
                'resolve_note' => $d->resolve_note,
                'user' => $d->user?->name,
                'created_at' => $d->created_at,
                'resolved_at' => $d->resolved_at,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'location.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $location = StockLocation::make($data['location']['type'], $data['location']['id']);
        $location->model();
        $location->assertAccess($request->user());

        $items = $data['items'];
        usort($items, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);
        $created = \Illuminate\Support\Facades\DB::transaction(fn () => collect($items)->map(fn ($it) => $this->defects->register($request->user(), $location, $it['variant_id'], $it['quantity'], $data['note'] ?? null)));

        return response()->json(['count' => $created->count(), 'numbers' => $created->pluck('number')], 201);
    }

    public function send(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'credit_supplier' => ['boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $credit = $request->boolean('credit_supplier');
        abort_if($credit && ! $request->user()->can('suppliers.manage'), 403, 'خصم التمن من حساب المورد محتاج صلاحية إدارة الموردين.');

        $list = $this->pending($request, $data['ids']);
        $total = $this->defects->send($request->user(), $list, $data['supplier_id'], $credit, $data['note'] ?? null);

        return response()->json(['count' => $list->count(), 'credited' => $credit ? Money::fmt($total) : null]);
    }

    public function scrap(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $this->defects->scrap($request->user(), $this->pending($request, [(int) $id])->first(), $data['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function restock(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $this->defects->restock($request->user(), $this->pending($request, [(int) $id])->first(), $data['note'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** الديفوهات المطلوبة لازم تكون لسه مستنية قرار وفي أماكن مسموحة للمستخدم */
    private function pending(Request $request, array $ids)
    {
        $q = Defect::whereIn('id', $ids);
        LocationAccess::scope($q, $request->user());
        $list = $q->get();
        abort_if($list->count() !== count(array_unique($ids)), 404, 'ديفوه مش موجود.');
        abort_if($list->contains(fn ($d) => $d->status !== 'pending'), 422, 'فيه ديفوه اتقفل قبل كده (اترجع أو اتعدم أو رجع للرف).');

        return $list;
    }
}

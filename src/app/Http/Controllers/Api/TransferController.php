<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockTransfer;
use App\Services\TransferService;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\StockLocation;
use App\Support\StockPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransferController extends Controller
{
    public function __construct(private TransferService $transfers)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['in_transit', 'received', 'cancelled'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $query = StockTransfer::query()->withCount('items');

        if (! $user->is_owner) {
            $ids = LocationAccess::ids($user);
            $query->where(function ($w) use ($ids) {
                $w->where(fn ($b) => $b->where('from_type', 'branch')->whereIn('from_id', $ids['branch']))
                  ->orWhere(fn ($b) => $b->where('from_type', 'warehouse')->whereIn('from_id', $ids['warehouse']))
                  ->orWhere(fn ($b) => $b->where('to_type', 'branch')->whereIn('to_id', $ids['branch']))
                  ->orWhere(fn ($b) => $b->where('to_type', 'warehouse')->whereIn('to_id', $ids['warehouse']));
            });
        }

        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 25);
        $names = LocationAccess::names();

        return response()->json([
            'data' => $page->getCollection()->map(fn ($t) => $this->present($t, $names, false))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $transfer = StockTransfer::with('items.variant.product', 'items.variant.size', 'items.variant.color')->findOrFail($id);
        $this->assertVisible($request, $transfer);

        return response()->json($this->present($transfer, LocationAccess::names(), true));
    }

    public function store(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'from.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'from.id' => ['required', 'integer'],
            'to.type' => ['required', Rule::in(['branch', 'warehouse'])],
            'to.id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        $from = StockLocation::make($data['from']['type'], $data['from']['id']);
        $to = StockLocation::make($data['to']['type'], $data['to']['id']);

        abort_if($from->same($to), 422, 'المصدر والوجهة لازم يكونوا مختلفين.');
        $from->activeModel();
        $to->activeModel();
        $from->assertAccess($request->user());

        $transfer = $this->transfers->create($request->user(), $from, $to, $data['items'], $data['note'] ?? null);

        return response()->json($this->present($transfer->load('items.variant.product', 'items.variant.size', 'items.variant.color'), LocationAccess::names(), true), 201);
    }

    public function receive(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.variant_id' => ['required', 'integer', 'distinct'],
            'items.*.received_quantity' => ['required', 'integer', 'min:0'],
        ]);

        $received = [];
        foreach ($data['items'] ?? [] as $item) {
            $received[(int) $item['variant_id']] = (int) $item['received_quantity'];
        }

        $transfer = $this->transfers->receive($request->user(), (int) $id, $received);

        return response()->json($this->present($transfer->load('items.variant.product', 'items.variant.size', 'items.variant.color'), LocationAccess::names(), true));
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        $transfer = $this->transfers->cancel($request->user(), (int) $id);

        return response()->json($this->present($transfer->load('items.variant.product', 'items.variant.size', 'items.variant.color'), LocationAccess::names(), true));
    }

    private function assertVisible(Request $request, StockTransfer $t): void
    {
        $user = $request->user();
        $ok = StockLocation::make($t->from_type, $t->from_id)->canBeUsedBy($user)
            || StockLocation::make($t->to_type, $t->to_id)->canBeUsedBy($user);
        abort_unless($ok, 403, 'ليس لديك صلاحية على هذا التحويل.');
    }

    private function present(StockTransfer $t, array $names, bool $withItems): array
    {
        $out = [
            'id' => $t->id,
            'number' => $t->number,
            'status' => $t->status,
            'has_discrepancy' => $t->has_discrepancy,
            'from' => StockPresenter::location($t->from_type, $t->from_id, $names),
            'to' => StockPresenter::location($t->to_type, $t->to_id, $names),
            'note' => $t->note,
            'sent_at' => $t->sent_at,
            'received_at' => $t->received_at,
            'cancelled_at' => $t->cancelled_at,
        ];

        if (isset($t->items_count)) {
            $out['items_count'] = $t->items_count;
        }

        if ($withItems) {
            $out['items'] = $t->items->map(fn ($i) => [
                'variant' => StockPresenter::variant($i->variant),
                'quantity' => $i->quantity,
                'received_quantity' => $i->received_quantity,
            ])->values();
        }

        return $out;
    }
}

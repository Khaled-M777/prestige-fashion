<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Services\SalesService;
use App\Services\ShiftSummaryService;
use App\Support\LocationAccess;
use App\Support\Audit;
use App\Support\Money;
use App\Support\StockLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShiftController extends Controller
{
    public function __construct(private SalesService $sales, private ShiftSummaryService $summaries)
    {
    }

    public function current(Request $request): JsonResponse
    {
        // ?branch_id= يشوف وردية فرع معيّن (شاشة فتح الوردية بتعرض لو فيه وردية مفتوحة في الفرع)
        $b = (int) $request->query('branch_id');
        if ($b > 0) {
            abort_unless($request->user()->canAccessBranch($b), 403, 'ليس لديك صلاحية على هذا الفرع.');
        }
        $shift = $this->sales->openShiftFor($request->user(), $b > 0 ? $b : null);

        return response()->json(['shift' => $shift ? $this->present($shift->load('user:id,name')) : null]);
    }

    public function open(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'opening_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
        ]);

        $location = StockLocation::make(StockLocation::BRANCH, $data['branch_id']);
        $location->activeModel();
        $location->assertAccess($request->user());

        // وردية واحدة مفتوحة لكل فرع: لو فيه وردية مفتوحة، المستخدم بيدخل عليها (مابتتفتحش تانية)
        $joined = false;
        $shift = DB::transaction(function () use ($request, $data, &$joined) {
            DB::table('branches')->where('id', $data['branch_id'])->lockForUpdate()->first();
            $open = Shift::where('branch_id', $data['branch_id'])->where('status', 'open')->orderBy('id')->first();
            if ($open) {
                $joined = true;

                return $open;
            }

            return Shift::create([
                'branch_id' => $data['branch_id'],
                'user_id' => $request->user()->id,
                'status' => 'open',
                'opening_cash' => Money::fmt(Money::cents($data['opening_cash'])),
                'opened_at' => \App\Support\Offline::at() ?? now(),
            ]);
        });

        return response()->json($this->present($shift->load('user:id,name')) + ['joined' => $joined], $joined ? 200 : 201);
    }

    public function close(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'closing_cash' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();

        $shift = DB::transaction(function () use ($id, $user, $data) {
            $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();

            // الوردية بتاعة الفرع: أي حد عنده صلاحية قفل الوردية في الفرع ده يقدر يقفلها
            abort_unless($user->canAccessBranch($shift->branch_id), 403, 'ليس لديك صلاحية إغلاق هذه الوردية.');
            abort_unless($shift->status === 'open', 422, 'الوردية مغلقة بالفعل.');

            $expected = $this->sales->expectedCash($shift);
            $closing = Money::cents($data['closing_cash']);

            $shift->update([
                'status' => 'closed',
                'expected_cash' => Money::fmt($expected),
                'closing_cash' => Money::fmt($closing),
                'difference' => Money::fmt($closing - $expected),
                'note' => $data['note'] ?? null,
                'closed_at' => \App\Support\Offline::at() ?? now(),
                'closed_by' => $user->id,
            ]);

            Audit::log('shift_closed', $shift, [], [
                'expected_cash' => $shift->expected_cash, 'closing_cash' => $shift->closing_cash, 'difference' => $shift->difference,
            ], $data['note'] ?? null);

            return $shift;
        });

        return response()->json($this->present($shift));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'closed'])],
            'branch_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Shift::query()->with('user:id,name');

        if (! $request->user()->is_owner) {
            $query->whereIn('branch_id', LocationAccess::ids($request->user())['branch']);
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['branch_id'])) {
            $query->where('branch_id', $data['branch_id']);
        }

        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($s) => $this->present($s))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $shift = Shift::with('user:id,name')->findOrFail($id);
        abort_unless($request->user()->canAccessBranch($shift->branch_id), 403, 'ليس لديك صلاحية على هذه الوردية.');

        return response()->json($this->present($shift));
    }

    /** تقرير الوردية الكامل: صاحب الوردية، أو المالك، أو اللي معاه shifts.view على الفرع */
    public function summary(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        $shift = Shift::findOrFail($id);

        $allowed = $user->is_owner
            || ($user->canAccessBranch($shift->branch_id) && ($user->can('shifts.view') || $user->can('shifts.open')));
        abort_unless($allowed, 403, 'ليس لديك صلاحية على هذه الوردية.');

        $withProfit = $user->is_owner || $user->can('reports.financial');

        return response()->json($this->summaries->build($shift, $withProfit));
    }

    private function present(Shift $s): array
    {
        $out = [
            'id' => $s->id,
            'branch_id' => $s->branch_id,
            'user' => $s->relationLoaded('user') ? $s->user?->name : null,
            'status' => $s->status,
            'opening_cash' => $s->opening_cash,
            'opened_at' => $s->opened_at,
            'closed_at' => $s->closed_at,
        ];

        if ($s->status === 'closed') {
            $out += ['expected_cash' => $s->expected_cash, 'closing_cash' => $s->closing_cash, 'difference' => $s->difference, 'note' => $s->note];
        } else {
            $out['expected_cash_now'] = Money::fmt($this->sales->expectedCash($s));
        }

        return $out;
    }
}

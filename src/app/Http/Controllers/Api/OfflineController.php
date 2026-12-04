<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\Sale;
use App\Services\SalesService;
use App\Support\CurrentTenant;
use App\Support\CustomerBranch;
use App\Support\Presenter;
use App\Support\StockLocation;
use App\Support\TenantSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * نسخة من بيانات الفرع بينزّلها الجهاز وهو أونلاين، عشان لو النت قطع يكمّل شغل:
 * المنتجات والأسعار والأرصدة، العملاء، الوردية، آخر الفواتير، شكل الإيصال.
 * التعديلات الإدارية (منتجات/أسعار/مخزون/إعدادات) مش أوفلاين: محتاجة نت.
 */
class OfflineController extends Controller
{
    public function __construct(private SalesService $sales)
    {
    }

    public function snapshot(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenant = app(CurrentTenant::class)->get();
        $settings = TenantSettings::for($tenant);

        $shift = $this->sales->openShiftFor($user);
        $branchId = $shift?->branch_id ?? $this->sales->activeBranchId($user) ?? $user->branches()->value('branches.id') ?? ($user->is_owner ? Branch::where('is_active', true)->value('id') : null);
        abort_unless($branchId, 422, 'مفيش فرع مربوط بحسابك.');
        abort_unless($user->canAccessBranch((int) $branchId), 403, 'ليس لديك صلاحية على هذا الفرع.');
        $branch = Branch::find($branchId);

        $out = [
            'generated_at' => now()->toIso8601String(),
            'user_id' => $user->id,
            'branch_id' => (int) $branchId,
            'allow_negative' => (bool) ($settings['allow_negative_stock'] ?? false),
            'offline_allow_negative' => (bool) ($settings['offline_allow_negative'] ?? false),
            'shift' => $shift ? ['id' => $shift->id, 'branch_id' => $shift->branch_id, 'status' => 'open', 'opening_cash' => $shift->opening_cash, 'opened_at' => $shift->opened_at, 'user' => $shift->user?->name] : null,
            'receipt' => app(ReceiptController::class)->offlineTemplate($branch),
            'products' => [], 'categories' => [], 'stock' => (object) [], 'customers' => [], 'sales' => [], 'employees' => [],
        ];

        if ($user->can('products.view') || $user->can('sales.create')) {
            $withCost = Presenter::canSeeCost($user);
            $out['products'] = Product::with(['category', 'variants.size', 'variants.color'])->where('is_active', true)->orderBy('name')->get()
                ->map(fn ($p) => Presenter::product($p, $withCost))->values();
            $out['categories'] = Category::where('is_active', true)->orderBy('name')->get(['id', 'name', 'parent_id', 'show_in_pos']);
            $out['stock'] = (object) DB::table('stock_levels')->where('tenant_id', $tenant->id)
                ->where('location_type', StockLocation::BRANCH)->where('location_id', $branchId)
                ->where('quantity', '!=', 0)->pluck('quantity', 'variant_id')->map(fn ($q) => (int) $q)->all();
        }

        if ($user->can('customers.view') || $user->can('sales.create')) {
            $request->headers->set('X-Branch-Id', (string) $branchId);
            $out['customers'] = CustomerBranch::scope(Customer::query(), $user)->where('is_active', true)
                ->orderByDesc('id')->limit(20000)->get(['id', 'name', 'phone', 'balance']);
        }

        // آخر الفواتير (للعرض والطباعة والمرتجع وهو أوفلاين)
        if ($user->can('sales.view')) {
            $ctl = app(SaleController::class);
            $out['sales'] = Sale::with('user:id,name', 'customer:id,name,phone', 'payments', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'returns.items', 'exchanges')
                ->where('branch_id', $branchId)->where('created_at', '>=', now()->subDays(30))
                ->orderByDesc('id')->limit(300)->get()->map(fn ($s) => $ctl->presentDetail($s))->values();
        }

        if (($settings['employees']['attendance'] ?? false) && $user->can('employees.attendance')) {
            $out['employees'] = Employee::where('is_active', true)->where(fn ($w) => $w->whereNull('branch_id')->orWhere('branch_id', $branchId))
                ->orderBy('name')->get(['id', 'name', 'job_title', 'branch_id']);
        }

        return response()->json($out);
    }
}

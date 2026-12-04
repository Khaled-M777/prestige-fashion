<?php

namespace App\Http\Controllers\Api;

use App\Support\LocationGuard;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\ProductService;
use App\Support\CurrentTenant;
use App\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function __construct(private ProductService $products)
    {
    }

    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    private function baseRules(?int $ignoreId = null): array
    {
        $tid = $this->tenantId();

        return [
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tid)],
            'description' => ['nullable', 'string', 'max:2000'],
            'season' => ['nullable', 'string', 'max:30'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'is_active' => ['boolean'],
            // فصل الفروع: المالك يحدد المنتج تبع أنهي فرع (0 = مشترك)، وغيره بيتسجّل على فرعه
            'branch_scope' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    private function branchScope(Request $request, array &$data): void
    {
        if (! array_key_exists('branch_scope', $data)) {
            return;
        }
        $b = (int) $data['branch_scope'];
        $u = $request->user();
        abort_unless($u->is_owner, 403, 'المالك بس اللي يحدد المنتج تبع أنهي فرع.');
        abort_if($b && ! \App\Models\Branch::whereKey($b)->exists(), 422, 'فرع غير موجود.');
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'active' => ['nullable', 'boolean'],
            'pos' => ['nullable', 'boolean'],
        ]);

        $search = trim((string) $request->query('search', ''));

        $page = Product::with(['category', 'variants.size', 'variants.color'])
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . mb_strtolower($search) . '%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like]));
            })
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->query('category_id')))
            ->when($request->filled('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            // شاشة البيع: منتجات الأقسام المخفية مابتظهرش في الكروت (بس بتظهر في البحث وبتتباع بالباركود)
            ->when($request->boolean('pos') && $search === '' && ! $request->filled('category_id'),
                fn ($q) => $q->whereDoesntHave('category', fn ($c) => $c->where('show_in_pos', false)))
            ->orderBy('name')
            ->paginate(30);

        $withCost = Presenter::canSeeCost($request->user());

        return response()->json([
            'data' => $page->getCollection()->map(fn ($p) => Presenter::product($p, $withCost))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $product = Product::with(['category', 'variants.size', 'variants.color'])->findOrFail($id);

        return response()->json(Presenter::product($product, Presenter::canSeeCost($request->user())));
    }

    /**
     * إنشاء منتج مع متغيراته بطريقتين:
     *  1) size_ids × color_ids: كل المقاسات بكل الألوان (أي واحدة ممكن تتساب فاضية).
     *  2) variants: قايمة توليفات محددة، لما مش كل مقاس ليه نفس الألوان.
     * لو مفيش ولا واحدة بيتعمل متغير واحد بدون مقاس ولون.
     */
    public function store(Request $request): JsonResponse
    {
        $tid = $this->tenantId();

        $data = $request->validate($this->baseRules() + [
            'size_ids' => ['array', 'max:30'],
            'size_ids.*' => ['integer', 'distinct', Rule::exists('sizes', 'id')->where('tenant_id', $tid)],
            'color_ids' => ['array', 'max:30'],
            'color_ids.*' => ['integer', 'distinct', Rule::exists('colors', 'id')->where('tenant_id', $tid)],

            // بديل عن size_ids × color_ids: قايمة توليفات محددة (مقاس معين بألوان معينة)
            'variants' => ['array', 'max:300'],
            'variants.*.size_id' => ['nullable', 'integer', Rule::exists('sizes', 'id')->where('tenant_id', $tid)],
            'variants.*.color_id' => ['nullable', 'integer', Rule::exists('colors', 'id')->where('tenant_id', $tid)],
            'variants.*.barcode' => ['nullable', 'string', 'regex:/^[0-9A-Za-z\-]{6,32}$/', 'distinct',
                Rule::unique('product_variants', 'barcode')->where('tenant_id', $tid)],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'variants.*.sale_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $this->branchScope($request, $data);

        // كود المنتج بيعمله السيستم لوحده ومش بيتغير (أي كود جاي من برا بيتجاهل)
        $product = DB::transaction(function () use ($data, $tid) {
            $product = Product::create(collect($data)->only([
                'name', 'category_id', 'description', 'season', 'cost_price', 'sale_price', 'is_active', 'branch_scope',
            ])->all() + ['code' => $this->products->nextCode($tid)]);

            if (! empty($data['variants'])) {
                // توليفات محددة: كل عنصر مقاس/لون (وممكن باركود وسعر خاص)
                foreach ($data['variants'] as $v) {
                    $this->products->createVariant($product, $v['size_id'] ?? null, $v['color_id'] ?? null, $v);
                }
            } else {
                // كل المقاسات × كل الألوان
                $sizes = $data['size_ids'] ?? [] ?: [null];
                $colors = $data['color_ids'] ?? [] ?: [null];

                foreach ($sizes as $sizeId) {
                    foreach ($colors as $colorId) {
                        $this->products->createVariant($product, $sizeId, $colorId);
                    }
                }
            }

            return $product;
        });

        $product->load(['category', 'variants.size', 'variants.color']);

        return response()->json(Presenter::product($product, true), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $rules = collect($this->baseRules($product->id))
            ->map(fn ($r, $k) => in_array($k, ['category_id', 'description', 'season', 'cost_price', 'is_active']) ? $r : array_merge(['sometimes'], $r))
            ->all();

        $data = $request->validate($rules);
        $this->branchScope($request, $data);
        $product->update($data);
        $product->load(['category', 'variants.size', 'variants.color']);

        return response()->json(Presenter::product($product, Presenter::canSeeCost($request->user())));
    }

    public function destroy(string $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        LocationGuard::assertVariantsDeletable($product->variants()->pluck('id')->all());

        DB::transaction(function () use ($product) {
            $product->variants()->delete();
            $product->delete();
        });

        return response()->json(['message' => 'تم حذف المنتج.']);
    }
}

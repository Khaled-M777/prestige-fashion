<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductService;
use App\Support\CurrentTenant;
use App\Support\LocationGuard;
use App\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VariantController extends Controller
{
    public function __construct(private ProductService $products)
    {
    }

    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    /**
     * بحث الكاشير: باركود أو SKU بالظبط الأول، وإلا بحث بالاسم أو الكود.
     * بيرجع المتغيرات النشطة بس.
     */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:100']]);
        $q = trim($data['q']);
        $withCost = Presenter::canSeeCost($request->user());

        $base = ProductVariant::with(['product', 'size', 'color'])
            ->where('is_active', true)
            ->whereHas('product', fn ($p) => $p->where('is_active', true));

        $exact = (clone $base)
            ->where(fn ($w) => $w->where('barcode', $q)->orWhere('sku', $q))
            ->get();

        $variants = $exact->isNotEmpty()
            ? $exact
            : (clone $base)->whereHas('product', function ($p) use ($q) {
                $like = '%' . mb_strtolower($q) . '%';
                $p->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like]));
            })->limit(20)->get();

        return response()->json([
            'data' => $variants->map(fn ($v) => Presenter::variant($v, $v->product, $withCost))->values(),
        ]);
    }

    public function store(Request $request, string $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $tid = $this->tenantId();

        $data = $request->validate([
            'size_id' => ['nullable', 'integer', Rule::exists('sizes', 'id')->where('tenant_id', $tid)],
            'color_id' => ['nullable', 'integer', Rule::exists('colors', 'id')->where('tenant_id', $tid)],
            'barcode' => ['nullable', 'string', 'regex:/^[0-9A-Za-z\-]{6,32}$/',
                Rule::unique('product_variants', 'barcode')->where('tenant_id', $tid)],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'is_active' => ['boolean'],
        ]);

        $variant = $this->products->createVariant($product, $data['size_id'] ?? null, $data['color_id'] ?? null, $data);
        $variant->load(['size', 'color']);

        return response()->json(Presenter::variant($variant, $product, true), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $variant = ProductVariant::with(['product', 'size', 'color'])->findOrFail($id);
        $tid = $this->tenantId();

        $data = $request->validate([
            'barcode' => ['sometimes', 'string', 'regex:/^[0-9A-Za-z\-]{6,32}$/',
                Rule::unique('product_variants', 'barcode')->where('tenant_id', $tid)->ignore($variant->id)],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $variant->update($data);

        return response()->json(Presenter::variant($variant->fresh(['product', 'size', 'color']), $variant->product, true));
    }

    public function destroy(string $id): JsonResponse
    {
        $variant = ProductVariant::findOrFail($id);
        LocationGuard::assertVariantsDeletable([$variant->id]);
        $variant->delete();

        return response()->json(['message' => 'تم حذف المتغير.']);
    }
}

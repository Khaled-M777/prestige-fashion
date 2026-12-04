<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** إدارة العروض (الأدمن): كل الأنواع من شاشة واحدة */
class PromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $list = Promotion::orderByDesc('id')->get();
        $stats = PromotionRedemption::query()
            ->select('promotion_id', DB::raw('count(*) as uses'), DB::raw('sum(amount) as total'))
            ->groupBy('promotion_id')->get()->keyBy('promotion_id');

        $catNames = Category::pluck('name', 'id');
        $prodIds = $list->pluck('product_ids')->filter()->flatten()->unique()->all();
        $prodNames = $prodIds ? Product::withTrashed()->whereIn('id', $prodIds)->get(['id', 'name', 'code'])->keyBy('id') : collect();

        return response()->json([
            'data' => $list->map(fn (Promotion $p) => $this->present($p, $stats->get($p->id), $catNames, $prodNames))->values(),
            // للفورم: الأقسام والفروع
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'branches' => \App\Models\Branch::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** بحث المنتجات لاختيارها في العرض */
    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $list = Product::query()
            ->when($q !== '', function ($w) use ($q) {
                $like = '%' . mb_strtolower(str_replace(['%', '_'], ['\\%', '\\_'], $q)) . '%';
                $w->where(fn ($x) => $x->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like]));
            })
            ->orderBy('name')->limit(20)->get(['id', 'name', 'code', 'sale_price']);

        return response()->json(['data' => $list]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $p = Promotion::create($data + ['created_by' => $request->user()->id]);
        Audit::log('promotion_created', $p, [], ['name' => $p->name, 'type' => $p->type, 'code' => $p->code]);

        return response()->json(['id' => $p->id], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $p = Promotion::findOrFail($id);
        $data = $this->validated($request, $p->id);
        $old = $p->only(['name', 'type', 'value', 'is_active', 'starts_at', 'ends_at', 'code']);
        $p->update($data);
        Audit::log('promotion_updated', $p, $old, $p->only(array_keys($old)));

        return response()->json(['ok' => true]);
    }

    /** تشغيل/إيقاف سريع */
    public function toggle($id): JsonResponse
    {
        $p = Promotion::findOrFail($id);
        $p->update(['is_active' => ! $p->is_active]);
        Audit::log('promotion_updated', $p, [], ['is_active' => $p->is_active]);

        return response()->json(['is_active' => $p->is_active]);
    }

    public function destroy($id): JsonResponse
    {
        $p = Promotion::findOrFail($id);
        Audit::log('promotion_deleted', $p, ['name' => $p->name, 'code' => $p->code], []);
        // الكود يتحرر عشان ينفع يتعمل عرض جديد بنفس الكود
        $p->forceFill(['code' => null, 'is_active' => false])->save();
        $p->delete();

        return response()->json(['ok' => true]);
    }

    // ===================== داخلي =====================

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $tid = app(CurrentTenant::class)->id();
        $request->merge(['code' => $request->filled('code') ? strtoupper(trim((string) $request->input('code'))) : null]);
        $type = $request->input('type');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'label' => ['nullable', 'string', 'max:120'],
            'type' => ['required', Rule::in(Promotion::TYPES)],
            'value_type' => [Rule::requiredIf(in_array($type, ['item_discount', 'order_discount', 'bundle'], true)), 'nullable', Rule::in($type === 'bundle' ? ['percent', 'fixed', 'price'] : ['percent', 'fixed'])],
            'value' => [Rule::requiredIf(in_array($type, ['item_discount', 'order_discount', 'bundle'], true)), 'nullable', 'numeric', 'gt:0', 'max:10000000'],
            'scope' => [Rule::requiredIf(in_array($type, ['item_discount', 'bxgy'], true)), 'nullable', Rule::in(['all', 'categories', 'products'])],
            'category_ids' => ['nullable', 'array', 'max:200'],
            'category_ids.*' => ['integer', Rule::exists('categories', 'id')->where('tenant_id', $tid)],
            'product_ids' => ['nullable', 'array', 'max:500'],
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('tenant_id', $tid)],
            'buy_qty' => [Rule::requiredIf($type === 'bxgy'), 'nullable', 'integer', 'min:1', 'max:50'],
            'get_qty' => [Rule::requiredIf($type === 'bxgy'), 'nullable', 'integer', 'min:1', 'max:50'],
            'get_percent' => [Rule::requiredIf($type === 'bxgy'), 'nullable', 'integer', 'min:1', 'max:100'],
            'min_subtotal' => [Rule::requiredIf($type === 'free_shipping'), 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'max_discount' => ['nullable', 'numeric', 'gt:0', 'max:10000000'],
            'code' => ['nullable', 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('promotions', 'code')->where('tenant_id', $tid)->ignore($ignoreId)],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'channel_pos' => ['boolean'],
            'channel_online' => ['boolean'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->where('tenant_id', $tid)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => array_merge(['nullable', 'date'], $request->filled('starts_at') ? ['after:starts_at'] : []),
            'is_active' => ['boolean'],
        ], [
            'code.regex' => 'الكود حروف إنجليزي وأرقام بس (من غير مسافات).',
            'code.unique' => 'الكود ده مستخدم في عرض تاني.',
            'ends_at.after' => 'تاريخ النهاية لازم يكون بعد البداية.',
        ]);

        $data['channel_pos'] = $request->boolean('channel_pos', true);
        $data['channel_online'] = $request->boolean('channel_online', true);
        if ($type === 'free_shipping') {
            $data['channel_pos'] = false; // الشحن للموقع بس
            $data['channel_online'] = true;
        }
        abort_unless($data['channel_pos'] || $data['channel_online'], 422, 'اختار العرض يشتغل فين (الفروع أو الموقع).');
        abort_if(($data['value_type'] ?? null) === 'percent' && (float) ($data['value'] ?? 0) > 100, 422, 'النسبة لازم تكون 100% أو أقل.');

        if ($type === 'bundle') {
            $data['scope'] = 'products'; // الباكدج دايماً منتجات محددة
            abort_if(count(array_unique($data['product_ids'] ?? [])) < 2, 422, 'الباكدج لازم يبقى فيه منتجين على الأقل.');
        }
        $scope = $data['scope'] ?? 'all';
        abort_if($scope === 'categories' && empty($data['category_ids']), 422, 'اختار قسم واحد على الأقل.');
        abort_if($scope === 'products' && empty($data['product_ids']), 422, 'اختار منتج واحد على الأقل.');

        // نظافة: الحقول اللي مالهاش علاقة بالنوع تتصفّر
        $data['scope'] = in_array($type, ['item_discount', 'bxgy', 'bundle'], true) ? $scope : 'all';
        $data['category_ids'] = $data['scope'] === 'categories' ? array_values(array_unique(array_map('intval', $data['category_ids']))) : null;
        $data['product_ids'] = $data['scope'] === 'products' ? array_values(array_unique(array_map('intval', $data['product_ids']))) : null;
        if ($type !== 'bxgy') {
            $data['buy_qty'] = $data['get_qty'] = $data['get_percent'] = null;
        }
        if (! in_array($type, ['item_discount', 'order_discount', 'bundle'], true)) {
            $data['value_type'] = null;
            $data['value'] = 0;
        }
        $data['branch_ids'] = $data['channel_pos'] && ! empty($data['branch_ids']) ? array_values(array_map('intval', $data['branch_ids'])) : null;
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    private function present(Promotion $p, $stat, $catNames, $prodNames): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'label' => $p->label,
            'type' => $p->type,
            'value_type' => $p->value_type,
            'value' => $p->value,
            'scope' => $p->scope,
            'category_ids' => $p->category_ids ?? [],
            'categories' => collect($p->category_ids ?? [])->map(fn ($id) => ['id' => $id, 'name' => $catNames[$id] ?? '#' . $id])->values(),
            'product_ids' => $p->product_ids ?? [],
            'products' => collect($p->product_ids ?? [])->map(fn ($id) => ['id' => $id, 'name' => $prodNames->get($id)?->name ?? '#' . $id, 'code' => $prodNames->get($id)?->code])->values(),
            'buy_qty' => $p->buy_qty,
            'get_qty' => $p->get_qty,
            'get_percent' => $p->get_percent,
            'min_subtotal' => $p->min_subtotal,
            'max_discount' => $p->max_discount,
            'code' => $p->code,
            'usage_limit' => $p->usage_limit,
            'per_customer_limit' => $p->per_customer_limit,
            'channel_pos' => $p->channel_pos,
            'channel_online' => $p->channel_online,
            'branch_ids' => $p->branch_ids ?? [],
            'starts_at' => $p->starts_at?->toIso8601String(),
            'ends_at' => $p->ends_at?->toIso8601String(),
            'is_active' => $p->is_active,
            'state' => $p->state(),
            'uses' => (int) ($stat->uses ?? 0),
            'total_discount' => Money::fmt(Money::cents($stat->total ?? 0)),
        ];
    }
}

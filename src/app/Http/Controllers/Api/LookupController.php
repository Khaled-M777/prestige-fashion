<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Support\Audit;
use App\Support\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * الأقسام والمقاسات والألوان في controller واحد بمسار lookups/{type}:
 * إضافة / تعديل / إيقاف / ترتيب / حذف (أو نقل منتجات القسم لقسم تاني قبل حذفه).
 * أي تعديل بيلمس المنتجات المرتبطة عشان الموقع ياخد الاسم/اللون الجديد في المزامنة الجاية.
 */
class LookupController extends Controller
{
    private const TYPES = [
        'categories' => Category::class,
        'sizes' => Size::class,
        'colors' => Color::class,
    ];

    private const COLUMN = ['sizes' => 'size_id', 'colors' => 'color_id'];

    private function modelClass(string $type): string
    {
        return self::TYPES[$type] ?? abort(404);
    }

    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    private function rules(string $type, ?int $ignoreId = null): array
    {
        $tid = $this->tenantId();
        $unique = fn ($col) => Rule::unique($type, $col)->where('tenant_id', $tid)->ignore($ignoreId)
            ->when($type === 'categories', fn ($r) => $r->where('branch_scope', $ignoreId ? (int) \App\Models\Category::whereKey($ignoreId)->value('branch_scope') : \App\Support\BranchContext::get()->newScope()));

        return match ($type) {
            'categories' => [
                'name' => ['required', 'string', 'max:100', $unique('name')],
                'parent_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tid)],
                'is_active' => ['boolean'],
                'show_in_pos' => ['boolean'],
            ],
            'sizes' => [
                'name' => ['required', 'string', 'max:50', $unique('name')],
                'code' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-]+$/', $unique('code')],
                'sort_order' => ['integer', 'min:0', 'max:65535'],
                'is_active' => ['boolean'],
            ],
            'colors' => [
                'name' => ['required', 'string', 'max:50', $unique('name')],
                'code' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-]+$/', $unique('code')],
                'hex' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'sort_order' => ['integer', 'min:0', 'max:65535'],
                'is_active' => ['boolean'],
            ],
        };
    }

    private function messages(): array
    {
        return [
            'name.unique' => 'الاسم ده موجود قبل كده.',
            'code.unique' => 'الكود ده مستخدم قبل كده.',
            'code.regex' => 'الكود حروف إنجليزي وأرقام بس (مثلاً XL أو BLK).',
            'hex.regex' => 'درجة اللون لازم تكون بالشكل #RRGGBB.',
        ];
    }

    public function index(Request $request, string $type): JsonResponse
    {
        $class = $this->modelClass($type);
        $query = $class::query();
        $query = $type === 'categories' ? $query->orderBy('name') : $query->orderBy('sort_order')->orderBy('name');
        $rows = $query->get();

        if ($request->boolean('counts')) {
            $counts = $this->usage($type);
            $children = $type === 'categories' ? Category::whereNotNull('parent_id')->selectRaw('parent_id, count(*) n')->groupBy('parent_id')->pluck('n', 'parent_id') : collect();
            $rows->each(function ($r) use ($counts, $children) {
                $r->setAttribute('products_count', (int) ($counts[$r->id] ?? 0));
                $r->setAttribute('children_count', (int) ($children[$r->id] ?? 0));
            });
        }

        return response()->json($rows);
    }

    /** عدد المنتجات (مش المحذوفة) اللي بتستخدم كل قسم/مقاس/لون */
    private function usage(string $type)
    {
        if ($type === 'categories') {
            return Product::whereNotNull('category_id')->selectRaw('category_id, count(*) n')->groupBy('category_id')->pluck('n', 'category_id');
        }
        $col = self::COLUMN[$type];

        return ProductVariant::whereNotNull($col)
            ->whereHas('product', fn ($p) => $p->whereNull('products.deleted_at'))
            ->selectRaw("$col, count(distinct product_id) n")->groupBy($col)->pluck('n', $col);
    }

    public function store(Request $request, string $type): JsonResponse
    {
        $class = $this->modelClass($type);
        $data = $request->validate($this->rules($type), $this->messages());
        $data['name'] = trim($data['name']);

        if ($type !== 'categories') {
            $data['code'] = strtoupper(trim($data['code'] ?? '')) ?: $this->makeCode($type, $data['name']);
            $data['sort_order'] ??= ((int) $class::max('sort_order')) + 1;
        }

        $item = $class::create($data);

        return response()->json($item->fresh(), 201);
    }

    /** كود تلقائي: من الاسم لو إنجليزي (XL / BLACK)، وإلا S1, S2 ... أو C1, C2 ... */
    private function makeCode(string $type, string $name): string
    {
        $class = $this->modelClass($type);
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 8));
        if ($base !== '' && ! $class::where('code', $base)->exists()) {
            return $base;
        }
        $prefix = $base !== '' ? substr($base, 0, 6) : ($type === 'sizes' ? 'S' : 'C');
        for ($i = 1; $i < 10000; $i++) {
            if (! $class::where('code', $prefix . $i)->exists()) {
                return $prefix . $i;
            }
        }
        abort(422, 'مش قادر أعمل كود تلقائي، اكتب كود بنفسك.');
    }

    public function update(Request $request, string $type, string $id): JsonResponse
    {
        $class = $this->modelClass($type);
        $item = $class::findOrFail($id);

        $rules = collect($this->rules($type, $item->id))
            ->map(fn ($r, $k) => in_array($k, ['name'], true) ? array_merge(['sometimes'], $r) : $r)
            ->all();
        $data = $request->validate($rules, $this->messages());

        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('code', $data)) {
            $code = strtoupper(trim((string) $data['code']));
            if ($code === '') {
                unset($data['code']);
            } else {
                $data['code'] = $code;
            }
        }

        if ($type === 'categories' && ! empty($data['parent_id'])) {
            abort_if((int) $data['parent_id'] === $item->id, 422, 'القسم مينفعش يبقى تابع لنفسه.');
            // منع اللفّة: الأب الجديد مايكونش من تحت القسم ده
            $p = Category::find($data['parent_id']);
            for ($depth = 0; $p && $depth < 50; $depth++) {
                abort_if($p->parent_id === $item->id, 422, 'مينفعش تحط القسم تحت قسم تابع له.');
                $p = $p->parent_id ? Category::find($p->parent_id) : null;
            }
        }

        $item->update($data);

        if ($item->wasChanged(['name', 'hex', 'sort_order', 'code'])) {
            $this->touchProducts($type, [$item->id]);
        }

        return response()->json($item->fresh());
    }

    /** ترتيب المقاسات/الألوان: ids بالترتيب الجديد */
    public function reorder(Request $request, string $type): JsonResponse
    {
        abort_if($type === 'categories', 404);
        $class = $this->modelClass($type);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
        ]);
        $ids = array_values($data['ids']);
        $found = $class::whereIn('id', $ids)->count();
        abort_if($found !== count($ids), 422, 'فيه عناصر مش موجودة.');

        DB::transaction(function () use ($class, $ids) {
            foreach ($ids as $i => $id) {
                $class::whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });
        $this->touchProducts($type, $ids);
        Audit::log('lookups_reordered', null, [], ['type' => $type, 'ids' => $ids]);

        return $this->index($request, $type);
    }

    public function destroy(Request $request, string $type, string $id): JsonResponse
    {
        $class = $this->modelClass($type);
        $item = $class::findOrFail($id);

        if ($type === 'categories') {
            abort_if(Category::where('parent_id', $item->id)->exists(), 422, 'القسم ده تحته أقسام فرعية. انقلها أو احذفها الأول.');

            $count = Product::withTrashed()->where('category_id', $item->id)->count();
            if ($count > 0) {
                $data = $request->validate([
                    'move_to' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $this->tenantId())],
                    'uncategorize' => ['boolean'],
                ]);
                $target = $data['move_to'] ?? null;
                if (! $target && empty($data['uncategorize'])) {
                    return response()->json([
                        'message' => "القسم ده فيه $count منتج. اختار قسم تنقلهم له، أو وقّف القسم بدل الحذف.",
                        'code' => 'in_use',
                        'products_count' => $count,
                    ], 422);
                }
                abort_if((int) $target === $item->id, 422, 'اختار قسم تاني غير اللي هتحذفه.');

                DB::transaction(function () use ($item, $target, $count) {
                    Product::withTrashed()->where('category_id', $item->id)->update(['category_id' => $target, 'updated_at' => now()]);
                    Audit::log('category_products_moved', $item, ['category_id' => $item->id], ['category_id' => $target], "$count منتج");
                    $item->delete();
                });

                return response()->json(['message' => 'اتنقلت المنتجات واتحذف القسم.', 'moved' => $count]);
            }

            $item->delete();

            return response()->json(['message' => 'تم الحذف.']);
        }

        $col = self::COLUMN[$type];
        $count = ProductVariant::withTrashed()->where($col, $item->id)->distinct()->count('product_id');
        if ($count > 0) {
            $what = $type === 'sizes' ? 'المقاس' : 'اللون';

            return response()->json([
                'message' => "$what ده مستخدم في $count منتج، فمينفعش يتحذف (عشان الفواتير والمخزون القديم). وقّفه بدل الحذف وهيختفي من الاختيارات.",
                'code' => 'in_use',
                'products_count' => $count,
            ], 422);
        }

        $item->delete();

        return response()->json(['message' => 'تم الحذف.']);
    }

    /** بيحدّث updated_at للمنتجات المرتبطة عشان مزامنة الموقع تاخد التغيير */
    private function touchProducts(string $type, array $ids): void
    {
        $q = Product::withTrashed();
        if ($type === 'categories') {
            $q->whereIn('category_id', $ids);
        } else {
            $col = self::COLUMN[$type];
            $q->whereIn('id', ProductVariant::withTrashed()->whereIn($col, $ids)->select('product_id'));
        }
        $q->update(['updated_at' => now()]);
    }
}

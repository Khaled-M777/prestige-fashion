<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Services\ProductService;
use App\Services\StockService;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\StockLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * استيراد المنتجات من CSV (احفظ ملف Excel كـ "CSV UTF-8").
 * صف لكل متغير (مقاس/لون). كل شيء أو لا شيء: لو أي صف فيه خطأ مفيش حاجة بتتسجل.
 * إعادة رفع نفس الملف آمنة: المتغيرات الموجودة بتتخطى.
 */
class ProductImportController extends Controller
{
    public const MAX_ROWS = 5000;
    private const COLUMNS = ['code', 'name', 'category', 'size', 'color', 'sale_price', 'cost_price', 'barcode', 'quantity'];

    public function __construct(private ProductService $products, private StockService $stock)
    {
    }

    public function template()
    {
        return Csv::download('products-template.csv', self::COLUMNS, [
            ['', 'Basic Tee', 'Tees', 'M', 'Black', '150', '60', '', '10'],
            ['', 'Basic Tee', 'Tees', 'L', 'Black', '150', '60', '', '8'],
            ['', 'Basic Tee', 'Tees', 'M', 'White', '150', '60', '', '5'],
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $user = $request->user();

        $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'dry_run' => ['nullable', 'boolean'],
            'create_lookups' => ['nullable', 'boolean'],
            'location.type' => ['nullable', Rule::in(['branch', 'warehouse'])],
            'location.id' => ['nullable', 'integer'],
        ]);

        $dry = $request->boolean('dry_run');
        $createLookups = $request->has('create_lookups') ? $request->boolean('create_lookups') : true;

        $parsed = Csv::parse((string) file_get_contents($request->file('file')->getRealPath()));
        // عمود الكود اختياري: لو فاضي السيستم بيعمل كود للمنتج الجديد لوحده (P0001 ...)
        foreach (['name', 'sale_price'] as $required) {
            abort_unless(in_array($required, $parsed['headers'], true), 422, "العمود المطلوب '$required' غير موجود في الملف.");
        }
        abort_if(count($parsed['rows']) === 0, 422, 'الملف فاضي.');
        abort_if(count($parsed['rows']) > self::MAX_ROWS, 422, 'الحد الأقصى ' . self::MAX_ROWS . ' صف في الملف الواحد.');

        $errors = [];
        $err = function (int $line, string $msg) use (&$errors) {
            if (count($errors) < 100) {
                $errors[] = ['line' => $line, 'error' => $msg];
            }
        };

        // ---- التحقق من الصفوف (من غير كتابة أي شيء) ----
        $categories = Category::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower($n) => $id])->all();
        $sizes = Size::get()->flatMap(fn ($s) => [mb_strtolower($s->name) => $s->id, mb_strtolower($s->code) => $s->id])->all();
        $colors = Color::get()->flatMap(fn ($c) => [mb_strtolower($c->name) => $c->id, mb_strtolower($c->code) => $c->id])->all();
        $existing = Product::pluck('id', 'code')->all();
        // من غير كود: المنتج بيتعرف بالاسم (لو موجود بنفس الاسم بنضيفله المقاسات/الألوان الجديدة)
        $existingByName = Product::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower(trim($n)) => $id])->all();
        $barcodesDb = ProductVariant::withTrashed()->pluck('id', 'barcode')->all();

        $rows = [];
        $seenCombo = [];
        $seenBarcode = [];
        $newLookups = ['category' => [], 'size' => [], 'color' => []];
        $needsLocation = false;

        foreach ($parsed['rows'] as $idx => $r) {
            $line = $parsed['lines'][$idx];
            $code = $r['code'] ?? '';
            $name = $r['name'] ?? '';
            if (mb_strlen($code) > 50) {
                $err($line, 'كود المنتج طويل (50 حرف كحد أقصى).');
                continue;
            }
            if ($name === '' || mb_strlen($name) > 255) {
                $err($line, 'اسم المنتج مطلوب.');
                continue;
            }
            $sale = Csv::number($r['sale_price'] ?? '', $parsed['delimiter']);
            $cost = ($r['cost_price'] ?? '') === '' ? null : Csv::number($r['cost_price'], $parsed['delimiter']);
            if ($sale === null || (float) $sale < 0 || (float) $sale > 9999999) {
                $err($line, 'سعر البيع غير صحيح.');
                continue;
            }
            if (($r['cost_price'] ?? '') !== '' && ($cost === null || (float) $cost < 0 || (float) $cost > 9999999)) {
                $err($line, 'سعر التكلفة غير صحيح.');
                continue;
            }

            $qtyRaw = $r['quantity'] ?? '';
            $qty = 0;
            if ($qtyRaw !== '') {
                $q = Csv::number($qtyRaw, $parsed['delimiter']);
                if ($q === null || (float) $q != (int) $q || (int) $q < 0 || (int) $q > 1000000) {
                    $err($line, 'الكمية لازم تكون رقم صحيح موجب.');
                    continue;
                }
                $qty = (int) $q;
                $needsLocation = $needsLocation || $qty > 0;
            }

            $catName = $r['category'] ?? '';
            $sizeName = $r['size'] ?? '';
            $colorName = $r['color'] ?? '';
            foreach ([['category', $catName, $categories], ['size', $sizeName, $sizes], ['color', $colorName, $colors]] as [$kind, $val, $known]) {
                if ($val !== '' && ! isset($known[mb_strtolower($val)])) {
                    if (! $createLookups) {
                        $err($line, "$kind '$val' غير موجود (فعّل create_lookups لإنشائه تلقائياً).");
                        continue 2;
                    }
                    if (mb_strlen($val) > 100) {
                        $err($line, "$kind '$val' طويل جداً.");
                        continue 2;
                    }
                    $newLookups[$kind][mb_strtolower($val)] = $val;
                }
            }

            $barcode = $r['barcode'] ?? '';
            if ($barcode !== '') {
                if (! preg_match('/^[0-9A-Za-z\-]{6,32}$/', $barcode)) {
                    $err($line, 'الباركود غير صالح (6-32 حرف/رقم).');
                    continue;
                }
                if (isset($seenBarcode[$barcode])) {
                    $err($line, 'الباركود مكرر داخل الملف.');
                    continue;
                }
                $seenBarcode[$barcode] = true;
            }

            $key = $code !== '' ? 'c:' . $code : 'n:' . mb_strtolower(trim($name));
            $combo = $key . '|' . mb_strtolower($sizeName) . '|' . mb_strtolower($colorName);
            if (isset($seenCombo[$combo])) {
                $err($line, 'نفس المقاس واللون مكرر لنفس المنتج في الملف.');
                continue;
            }
            $seenCombo[$combo] = true;

            $barcodeDb = $barcode !== '' && isset($barcodesDb[$barcode]);
            $rows[] = compact('line', 'key', 'code', 'name', 'catName', 'sizeName', 'colorName', 'sale', 'cost', 'barcode', 'barcodeDb', 'qty');
        }

        $location = null;
        if ($needsLocation) {
            if (! $request->input('location.type') || ! $request->input('location.id')) {
                $err(0, 'الملف فيه كميات: حدد الموقع (location.type و location.id) اللي هتتسجل عليه.');
            } else {
                $location = StockLocation::make($request->input('location.type'), $request->input('location.id'));
                $location->activeModel();
                $location->assertAccess($user);
                abort_unless($user->is_owner || $user->can('inventory.receive'), 403, 'ليس لديك صلاحية تسجيل كميات.');
            }
        }

        if ($errors) {
            return response()->json(['message' => 'الملف فيه أخطاء ولم يتم استيراد شيء.', 'errors' => $errors], 422);
        }

        // ---- التنفيذ (أو المعاينة) ----
        [$newCats, $newSizes, $newColors] = [$newLookups['category'], $newLookups['size'], $newLookups['color']];
        $summary = [
            'dry_run' => $dry, 'rows' => count($rows),
            'new_categories' => count($newCats), 'new_sizes' => count($newSizes), 'new_colors' => count($newColors),
            'new_products' => 0, 'products_with_new_variants' => 0, 'new_variants' => 0, 'skipped_variants' => 0, 'stock_units' => 0,
        ];

        $grouped = [];
        foreach ($rows as $r) {
            $grouped[$r['key']][] = $r;
        }

        $run = function () use ($grouped, $existing, $existingByName, $tid, $location, $user, $dry, &$summary, $newCats, $newSizes, $newColors) {
            $catIds = Category::pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [mb_strtolower($n) => $id])->all();
            $sizeIds = Size::get()->flatMap(fn ($s) => [mb_strtolower($s->name) => $s->id, mb_strtolower($s->code) => $s->id])->all();
            $colorIds = Color::get()->flatMap(fn ($c) => [mb_strtolower($c->name) => $c->id, mb_strtolower($c->code) => $c->id])->all();

            if (! $dry) {
                foreach ($newCats as $key => $val) {
                    $catIds[$key] = Category::create(['name' => $val])->id;
                }
                foreach ($newSizes as $key => $val) {
                    $sizeIds[$key] = Size::create(['name' => $val, 'code' => $this->uniqueCode(Size::class, $val, 'S'), 'sort_order' => 0])->id;
                }
                foreach ($newColors as $key => $val) {
                    $colorIds[$key] = Color::create(['name' => $val, 'code' => $this->uniqueCode(Color::class, $val, 'C')])->id;
                }
            }

            foreach ($grouped as $list) {
                $first = $list[0];
                $code = $first['code'];
                $existingId = $code !== '' ? ($existing[$code] ?? null) : ($existingByName[mb_strtolower(trim($first['name']))] ?? null);
                $product = $existingId ? Product::find($existingId) : null;
                $createdVariants = 0;

                if (! $product) {
                    $summary['new_products']++;
                    if (! $dry) {
                        $product = Product::create([
                            'name' => $first['name'], 'code' => $code !== '' ? $code : $this->products->nextCode($tid),
                            'category_id' => $first['catName'] !== '' ? $catIds[mb_strtolower($first['catName'])] : null,
                            'sale_price' => $first['sale'], 'cost_price' => $first['cost'] ?? 0, 'is_active' => true,
                        ]);
                    }
                }

                foreach ($list as $r) {
                    $sizeId = $r['sizeName'] !== '' ? ($sizeIds[mb_strtolower($r['sizeName'])] ?? null) : null;
                    $colorId = $r['colorName'] !== '' ? ($colorIds[mb_strtolower($r['colorName'])] ?? null) : null;

                    if ($product && $this->variantExists($product, $sizeId, $colorId)) {
                        $summary['skipped_variants']++;
                        continue;
                    }

                    abort_if($r['barcodeDb'], 422, 'الباركود مكرر ومستخدم بالفعل (سطر ' . $r['line'] . ').');

                    $summary['new_variants']++;
                    $createdVariants++;
                    $summary['stock_units'] += $r['qty'];

                    if ($dry) {
                        continue;
                    }

                    $attrs = ['barcode' => $r['barcode'] ?: null];
                    if (Money::cents($r['sale']) !== Money::cents($product->sale_price)) {
                        $attrs['sale_price'] = $r['sale'];
                    }
                    if ($r['cost'] !== null && Money::cents($r['cost']) !== Money::cents($product->cost_price)) {
                        $attrs['cost_price'] = $r['cost'];
                    }
                    $variant = $this->products->createVariant($product, $sizeId, $colorId, $attrs);

                    if ($r['qty'] > 0 && $location) {
                        $this->stock->change($location, $variant->id, $r['qty'], 'import', $user->id, 'استيراد منتجات', 'import', null);
                    }
                }

                if ($existingId && $createdVariants > 0) {
                    $summary['products_with_new_variants']++;
                }
            }
        };

        if ($dry) {
            $run();
        } else {
            DB::transaction($run);
            Audit::log('products_imported', null, [], $summary, $request->file('file')->getClientOriginalName());
        }

        return response()->json($summary);
    }

    private function variantExists(Product $product, ?int $sizeId, ?int $colorId): bool
    {
        return ProductVariant::withTrashed()->where('product_id', $product->id)
            ->when($sizeId, fn ($q) => $q->where('size_id', $sizeId), fn ($q) => $q->whereNull('size_id'))
            ->when($colorId, fn ($q) => $q->where('color_id', $colorId), fn ($q) => $q->whereNull('color_id'))
            ->exists();
    }

    /** كود قصير فريد للمقاس/اللون الجديد (الاسم نفسه لو لاتيني وقصير، وإلا حرف + رقم) */
    private function uniqueCode(string $model, string $name, string $prefix): string
    {
        $base = preg_match('/^[A-Za-z0-9\-]{1,10}$/', $name) ? strtoupper($name) : '';
        $code = $base;
        $n = $model::count();

        while ($code === '' || $model::withoutGlobalScopes()->where('tenant_id', app(CurrentTenant::class)->id())->where('code', $code)->exists()) {
            $code = $prefix . (++$n);
        }

        return $code;
    }
}

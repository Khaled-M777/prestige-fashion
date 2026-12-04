<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\Size;
use App\Models\Tenant;
use App\Services\ProductService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use App\Support\StockLocation;
use Illuminate\Database\Seeder;

/**
 * منتجات تجريبية برصيد افتتاحي في كل فرع (للتطوير فقط).
 * التشغيل: php artisan db:seed --class=DemoProductsSeeder
 * آمن للتكرار: المنتج الموجود بنفس الكود بيتخطى.
 */
class DemoProductsSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('slug', 'samy')->first();
        if (! $tenant) {
            $this->command?->warn('المتجر التجريبي samy مش موجود. شغّل DemoTenantSeeder الأول.');

            return;
        }

        $products = app(ProductService::class);
        $stock = app(StockService::class);

        app(CurrentTenant::class)->runAs($tenant, function () use ($products, $stock) {
            $sizes = Size::pluck('id', 'code');
            $colors = Color::pluck('id', 'code');
            $branches = Branch::where('is_active', true)->get();

            $catalog = [
                ['TS-100', 'تيشيرت قطن بيسك', 'تيشرتات', 250, 120, ['S', 'M', 'L', 'XL'], ['BLK', 'WHT']],
                ['SH-200', 'قميص كلاسيك', 'قمصان', 450, 220, ['M', 'L', 'XL'], ['WHT', 'NVY']],
                ['PN-300', 'بنطلون جينز', 'بناطيل', 700, 350, ['S', 'M', 'L', 'XL'], ['NVY', 'BLK']],
                ['JK-400', 'جاكيت خفيف', 'جاكيتات', 1200, 600, ['M', 'L', 'XL'], ['BEG', 'BLK']],
            ];

            $made = 0;
            foreach ($catalog as [$code, $name, $cat, $sale, $cost, $sz, $cl]) {
                if (Product::where('code', $code)->exists()) {
                    continue;
                }

                $product = Product::create([
                    'name' => $name, 'code' => $code,
                    'category_id' => Category::firstOrCreate(['name' => $cat])->id,
                    'sale_price' => $sale, 'cost_price' => $cost, 'is_active' => true,
                ]);

                foreach ($sz as $s) {
                    foreach ($cl as $c) {
                        $variant = $products->createVariant($product, $sizes[$s] ?? null, $colors[$c] ?? null);
                        foreach ($branches as $branch) {
                            $stock->change(StockLocation::make(StockLocation::BRANCH, $branch->id), $variant->id, 10, 'import', null, 'رصيد افتتاحي تجريبي');
                        }
                        $made++;
                    }
                }
            }

            $this->command?->info("تم إنشاء {$made} صنف تجريبي.");
        });
    }
}

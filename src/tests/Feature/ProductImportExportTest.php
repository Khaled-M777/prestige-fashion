<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Color;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Support\Barcode;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class ProductImportExportTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    private const CSV = "code,name,category,size,color,sale_price,cost_price,barcode,quantity\n"
        . "T100,Basic Tee,Shirts,M,Black,150,60,,10\n"
        . "T100,Basic Tee,Shirts,L,Black,150,60,,8\n"
        . "T100,Basic Tee,Shirts,M,Red,170,60,,5\n"
        . "T200,Plain Cap,,,,80,,,3\n";

    private function upload(array $t, string $who, string $csv, array $extra = [])
    {
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);

        return $this->actingAs($t[$who], 'sanctum')->post('/api/products/import', array_merge(['file' => $file], $extra), ['Accept' => 'application/json']);
    }

    private function wh(array $t): array
    {
        return ['location' => ['type' => 'warehouse', 'id' => $t['w']]];
    }

    public function test_template_downloads_as_excel_friendly_csv(): void
    {
        $t = $this->makeTenant();
        $res = $this->actingAs($t['owner'], 'sanctum')->get('/api/products/import-template')->assertOk();
        $body = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF" . 'code,name,category,size,color,sale_price,cost_price,barcode,quantity', $body);
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $t = $this->makeTenant();
        $before = Product::withoutGlobalScopes()->count();

        $this->upload($t, 'owner', self::CSV, $this->wh($t) + ['dry_run' => 1])->assertOk()
            ->assertJsonPath('dry_run', true)->assertJsonPath('new_products', 2)->assertJsonPath('new_variants', 4)
            ->assertJsonPath('new_categories', 1)->assertJsonPath('new_sizes', 1)->assertJsonPath('new_colors', 1)->assertJsonPath('stock_units', 26);

        $this->assertSame($before, Product::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('stock_levels')->where('location_type', 'warehouse')->count());
    }

    public function test_import_creates_products_variants_barcodes_lookups_and_opening_stock(): void
    {
        $t = $this->makeTenant();

        $this->upload($t, 'owner', self::CSV, $this->wh($t))->assertOk()
            ->assertJsonPath('new_products', 2)->assertJsonPath('new_variants', 4)->assertJsonPath('skipped_variants', 0);

        $p = $this->req($t, 'owner', 'get', '/api/products?search=T100')->assertOk()->json('data.0');
        $this->assertSame('Basic Tee', $p['name']);
        $this->assertCount(3, $p['variants']);

        // باركود EAN-13 صالح لكل متغير، والمتغير الأحمر بسعر خاص 170
        foreach ($p['variants'] as $v) {
            $this->assertTrue(Barcode::isValidEan13($v['barcode']));
        }
        $red = collect($p['variants'])->first(fn ($v) => ($v['color']['name'] ?? null) === 'Red');
        $this->assertEquals(170.0, (float) $red['sale_price']);
        $black = collect($p['variants'])->first(fn ($v) => ($v['color']['name'] ?? null) === 'Black');
        $this->assertEquals(150.0, (float) $black['sale_price']);

        $variants = ProductVariant::withoutGlobalScopes()->whereIn('product_id', Product::withoutGlobalScopes()->where('code', 'T100')->pluck('id'))->get();
        $this->assertSame(23, (int) DB::table('stock_levels')->where('location_type', 'warehouse')->whereIn('variant_id', $variants->pluck('id'))->sum('quantity'));
        $cap = Product::withoutGlobalScopes()->where('code', 'T200')->first();
        $capVariant = ProductVariant::withoutGlobalScopes()->where('product_id', $cap->id)->first();
        $this->assertSame(3, $this->qty('warehouse', $t['w'], $capVariant->id));
        $this->assertNull($capVariant->size_id);

        $this->assertSame(1, DB::table('categories')->where('name', 'Shirts')->count());
        $this->assertSame(1, DB::table('sizes')->where('name', 'L')->count());
        $this->assertSame(1, DB::table('colors')->where('name', 'Red')->count());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('event', 'products_imported')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('type', 'import')->where('variant_id', $capVariant->id)->count());
    }

    public function test_reimporting_the_same_file_is_idempotent(): void
    {
        $t = $this->makeTenant();
        $this->upload($t, 'owner', self::CSV, $this->wh($t))->assertOk();
        $products = Product::withoutGlobalScopes()->count();
        $stock = (int) DB::table('stock_levels')->sum('quantity');

        $this->upload($t, 'owner', self::CSV, $this->wh($t))->assertOk()
            ->assertJsonPath('new_products', 0)->assertJsonPath('new_variants', 0)->assertJsonPath('skipped_variants', 4);

        $this->assertSame($products, Product::withoutGlobalScopes()->count());
        $this->assertSame($stock, (int) DB::table('stock_levels')->sum('quantity'));
    }

    public function test_new_variants_are_added_to_existing_products_only(): void
    {
        $t = $this->makeTenant();
        $csv = "code,name,size,color,sale_price\nT1,Tee,M,Black,100\nT1,Tee,L,Black,100\n";   // M-Black موجود، L-Black جديد

        $this->upload($t, 'owner', $csv)->assertOk()
            ->assertJsonPath('new_products', 0)->assertJsonPath('new_variants', 1)->assertJsonPath('skipped_variants', 1)
            ->assertJsonPath('products_with_new_variants', 1);
        $this->assertSame(3, ProductVariant::withoutGlobalScopes()->where('product_id', Product::withoutGlobalScopes()->where('code', 'T1')->value('id'))->count());
    }

    public function test_any_error_aborts_everything_and_lists_row_numbers(): void
    {
        $t = $this->makeTenant();
        $before = Product::withoutGlobalScopes()->count();

        $csv = "code,name,size,color,sale_price,barcode,quantity\n"
            . "A1,Good,M,Black,100,,\n"                // سطر 2 سليم
            . ",NoCode,M,Black,100,,\n"                // سطر 3: بدون كود (مسموح: السيستم بيعمل الكود)
            . "A2,BadPrice,M,Black,abc,,\n"            // سطر 4
            . "A3,BadBarcode,M,Black,10,12,\n"         // سطر 5
            . "A4,Dup,M,Black,10,,\nA4,Dup,M,Black,10,,\n"   // سطر 7 مكرر
            . "A5,Qty,M,Black,10,,2.5\n";              // سطر 8 كمية كسرية

        $res = $this->upload($t, 'owner', $csv)->assertStatus(422);
        $lines = array_column($res->json('errors'), 'line');
        $this->assertSame([4, 5, 7, 8], $lines);
        $this->assertSame($before, Product::withoutGlobalScopes()->count());

        // كميات بدون موقع
        $this->upload($t, 'owner', "code,name,sale_price,quantity\nQ1,Q,10,5\n")->assertStatus(422);
        // أعمدة ناقصة
        $this->upload($t, 'owner', "code,name\nQ1,Q\n")->assertStatus(422);
        // create_lookups=false مع مقاس جديد
        $this->upload($t, 'owner', "code,name,size,sale_price\nQ1,Q,XXL,10\n", ['create_lookups' => 0])->assertStatus(422);
        $this->assertSame(0, DB::table('sizes')->where('name', 'XXL')->count());
    }

    public function test_existing_barcode_is_rejected_and_rolls_back(): void
    {
        $t = $this->makeTenant();
        $existing = ProductVariant::withoutGlobalScopes()->find($t['v1'])->barcode;

        $csv = "code,name,sale_price,barcode\nB1,First,10,\nB2,Second,10,$existing\n";
        $this->upload($t, 'owner', $csv)->assertStatus(422);
        $this->assertSame(0, Product::withoutGlobalScopes()->whereIn('code', ['B1', 'B2'])->count());

        // باركود يدوي جديد مقبول
        $this->upload($t, 'owner', "code,name,sale_price,barcode\nB3,Third,10,ABC12345\n")->assertOk();
        $this->assertSame(1, ProductVariant::withoutGlobalScopes()->where('barcode', 'ABC12345')->count());
    }

    public function test_excel_style_files_semicolons_arabic_digits_and_windows_1256(): void
    {
        $t = $this->makeTenant();
        $utf8 = "code;name;sale_price;cost_price;quantity\nAR1;قميص قطن;١٥٠,50;٦٠;٤\n";
        $this->upload($t, 'owner', $utf8, $this->wh($t))->assertOk()->assertJsonPath('new_variants', 1);
        $p = Product::withoutGlobalScopes()->where('code', 'AR1')->first();
        $this->assertSame('قميص قطن', $p->name);
        $this->assertEquals(150.5, (float) $p->sale_price);

        $win = strtr("code;name;sale_price\nAR2;بنطلون;99\n", array_flip(\App\Support\Csv::CP1256));
        $this->assertFalse(mb_check_encoding($win, 'UTF-8'));
        $this->upload($t, 'owner', $win)->assertOk();
        $this->assertSame('بنطلون', Product::withoutGlobalScopes()->where('code', 'AR2')->value('name'));
    }

    public function test_import_permissions(): void
    {
        $t = $this->makeTenant();
        $this->upload($t, 'cashier', self::CSV)->assertForbidden();
        $this->upload($t, 'manager', self::CSV)->assertForbidden();
        $this->actingAs($t['manager'], 'sanctum')->get('/api/products/import-template')->assertForbidden();
    }

    // ------------------------------------------------------------------ التصدير

    private function csv(array $t, string $who, string $url): array
    {
        $res = $this->actingAs($t[$who], 'sanctum')->get($url)->assertOk();
        $body = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $rows = array_map('str_getcsv', array_filter(explode("\n", substr($body, 3))));

        return $rows;
    }

    public function test_exports_need_permission_and_hide_cost_without_financial(): void
    {
        $t = $this->makeTenant();
        $this->actingAs($t['cashier'], 'sanctum')->get('/api/exports/products')->assertForbidden();
        $this->actingAs($t['manager'], 'sanctum')->get('/api/exports/products')->assertForbidden();
        $this->actingAs($t['owner'], 'sanctum')->get('/api/exports/nothing')->assertNotFound();

        $owner = $this->csv($t, 'owner', '/api/exports/products');
        $this->assertContains('cost_price', $owner[0]);
        $exp = $this->csv($t, 'exporter', '/api/exports/products');
        $this->assertNotContains('cost_price', $exp[0]);
        $this->assertCount(3, $exp);                                  // هيدر + متغيرين

        // العملاء/الموردين أرصدة مالية: للمالي بس
        $this->actingAs($t['exporter'], 'sanctum')->get('/api/exports/customers')->assertForbidden();
        $this->actingAs($t['exporter'], 'sanctum')->get('/api/exports/suppliers')->assertForbidden();
    }

    public function test_products_and_stock_exports(): void
    {
        $t = $this->makeTenant();
        $rows = $this->csv($t, 'owner', '/api/exports/products');
        $h = array_flip($rows[0]);
        $this->assertSame('T1', $rows[1][$h['code']]);
        $this->assertSame('20', $rows[1][$h['stock']]);
        $this->assertSame('100.00', $rows[1][$h['sale_price']]);
        $this->assertSame('40.00', $rows[1][$h['cost_price']]);

        $stock = $this->csv($t, 'owner', '/api/exports/stock');
        $sh = array_flip($stock[0]);
        $this->assertCount(3, $stock);
        $this->assertSame('Branch A', $stock[1][$sh['location']]);
        $this->assertSame('800.00', $stock[1][$sh['value']]);          // 20 × 40

        $exp = $this->csv($t, 'exporter', '/api/exports/stock');
        $this->assertNotContains('value', $exp[0]);
    }

    public function test_sales_and_sale_items_exports_use_the_tenant_timezone_and_scope(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 2, 'discount' => 20]], 180)->assertCreated();
        $d = now('Africa/Cairo')->toDateString();

        $sales = $this->csv($t, 'owner', "/api/exports/sales?from=$d&to=$d");
        $this->assertCount(2, $sales);
        $h = array_flip($sales[0]);
        $this->assertSame('180.00', $sales[1][$h['total']]);
        $this->assertSame('20.00', $sales[1][$h['discount']]);
        $this->assertSame('Branch A', $sales[1][$h['branch']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $sales[1][$h['date']]);

        $items = $this->csv($t, 'owner', "/api/exports/sale_items?from=$d&to=$d");
        $ih = array_flip($items[0]);
        $this->assertSame('2', $items[1][$ih['quantity']]);
        $this->assertSame('40.00', $items[1][$ih['unit_cost']]);
        $this->assertNotContains('unit_cost', $this->csv($t, 'exporter', "/api/exports/sale_items?from=$d&to=$d")[0]);

        $this->actingAs($t['owner'], 'sanctum')->get('/api/exports/sales?from=2020-01-01&to=2030-01-01')->assertStatus(422);
        $empty = $this->csv($t, 'owner', '/api/exports/sales?from=2020-01-01&to=2020-01-02');
        $this->assertCount(1, $empty);
    }

    public function test_customers_suppliers_expenses_exports(): void
    {
        $t = $this->makeTenant();
        $cid = $this->req($t, 'owner', 'post', '/api/customers', ['name' => 'Ali', 'credit_limit' => 500])->json('id');
        $this->req($t, 'owner', 'post', "/api/customers/$cid/adjust", ['amount' => 120, 'note' => 'opening'])->assertOk();
        $this->req($t, 'owner', 'post', '/api/suppliers', ['name' => 'Sup'])->assertCreated();
        $cat = $this->req($t, 'owner', 'post', '/api/expense-categories', ['name' => 'Rent'])->json('id');
        $this->req($t, 'owner', 'post', '/api/expenses', ['category_id' => $cat, 'amount' => 70, 'method' => 'card', 'branch_id' => $t['a'], 'description' => 'oct'])->assertCreated();

        $c = $this->csv($t, 'owner', '/api/exports/customers');
        $this->assertSame(['Ali', '', '', '500.00', '120.00', '1'], $c[1]);
        $this->assertCount(2, $this->csv($t, 'owner', '/api/exports/suppliers'));

        $e = $this->csv($t, 'owner', '/api/exports/expenses?from=' . now('Africa/Cairo')->toDateString() . '&to=' . now('Africa/Cairo')->toDateString());
        $this->assertSame('Rent', $e[1][1]);
        $this->assertSame('70.00', $e[1][3]);
        $this->assertSame('Branch A', $e[1][2]);
    }

    public function test_csv_injection_is_neutralised(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'post', '/api/products', ['name' => '=HYPERLINK("http://evil","x")', 'code' => 'EVIL', 'sale_price' => 10])->assertCreated();
        $body = $this->actingAs($t['owner'], 'sanctum')->get('/api/exports/products')->streamedContent();
        $this->assertStringContainsString("\"'=HYPERLINK", $body);
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
        $this->assertStringNotContainsString('"=HYPERLINK', $body);
        // الأرقام السالبة الحقيقية ما بتتغيرش
        $this->assertSame('-30.00', \App\Support\Csv::safe('-30.00'));
        $this->assertSame("'-cmd", \App\Support\Csv::safe('-cmd'));
    }

    /** الـ streaming بيشتغل بعد انتهاء الـ middleware: لازم العزل يفضل شغال */
    public function test_exports_are_isolated_between_tenants(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $this->req($b, 'owner', 'post', '/api/customers', ['name' => 'BetaOnly'])->assertCreated();
        $this->req($b, 'owner', 'post', '/api/suppliers', ['name' => 'BetaSupplier'])->assertCreated();
        $cat = $this->req($b, 'owner', 'post', '/api/expense-categories', ['name' => 'BetaCat'])->json('id');
        $this->req($b, 'owner', 'post', '/api/expenses', ['category_id' => $cat, 'amount' => 5, 'method' => 'card', 'description' => 'BetaExpense'])->assertCreated();
        $this->req($a, 'owner', 'post', '/api/customers', ['name' => 'AlphaOnly'])->assertCreated();

        $d = now('Africa/Cairo')->toDateString();
        foreach (['customers', 'suppliers', "expenses?from=$d&to=$d", 'stock', 'products'] as $type) {
            $forAlpha = $this->actingAs($a['owner'], 'sanctum')->get("/api/exports/$type")->streamedContent();
            $this->assertStringNotContainsString('Beta', $forAlpha, "alpha export '$type' leaked beta data");
        }

        $this->assertStringContainsString('BetaOnly', $this->actingAs($b['owner'], 'sanctum')->get('/api/exports/customers')->streamedContent());
        $this->assertStringContainsString('BetaSupplier', $this->actingAs($b['owner'], 'sanctum')->get('/api/exports/suppliers')->streamedContent());
        $this->assertStringContainsString('BetaExpense', $this->actingAs($b['owner'], 'sanctum')->get("/api/exports/expenses?from=$d&to=$d")->streamedContent());
        $this->assertStringContainsString('AlphaOnly', $this->actingAs($a['owner'], 'sanctum')->get('/api/exports/customers')->streamedContent());

        // المخزون: نفس عدد الصفوف بالظبط (متغيرين) مش متضاعف
        $this->assertCount(3, $this->csv($a, 'owner', '/api/exports/stock'));
    }

    public function test_import_without_codes_generates_them_and_groups_by_name(): void
    {
        $t = $this->makeTenant();
        $csv = "name,size,sale_price\nHoodie Zip,M,500\nHoodie Zip,L,500\nCargo Pants,,400\n";
        $this->upload($t, 'owner', $csv)->assertOk()->assertJson(['new_products' => 2, 'new_variants' => 3]);

        $hoodie = Product::withoutGlobalScopes()->where('tenant_id', $t['tenant']->id)->where('name', 'Hoodie Zip')->first();
        $this->assertMatchesRegularExpression('/^P\d{4}$/', $hoodie->code);
        $this->assertSame(2, ProductVariant::withoutGlobalScopes()->where('product_id', $hoodie->id)->count());

        // نفس الاسم من غير كود تاني: بيضيف المقاس الجديد على نفس المنتج
        $this->upload($t, 'owner', "name,size,sale_price\nHoodie Zip,XL,500\n")->assertOk()->assertJson(['new_products' => 0, 'new_variants' => 1]);
        $this->assertSame(3, ProductVariant::withoutGlobalScopes()->where('product_id', $hoodie->id)->count());
    }
}

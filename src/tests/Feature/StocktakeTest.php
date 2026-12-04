<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class StocktakeTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    private function start(array $t, string $who = 'owner', ?int $branch = null, array $extra = [])
    {
        return $this->req($t, $who, 'post', '/api/stocktakes', array_merge([
            'location' => ['type' => 'branch', 'id' => $branch ?? $t['a']],
        ], $extra));
    }

    private function countItems(array $t, int $id, array $items, string $mode = 'set', string $who = 'owner')
    {
        return $this->req($t, $who, 'post', "/api/stocktakes/$id/count", ['mode' => $mode, 'items' => $items]);
    }

    public function test_starting_a_stocktake_lists_stocked_variants_and_allows_one_open_per_location(): void
    {
        $t = $this->makeTenant();

        $res = $this->start($t)->assertCreated()->assertJsonPath('status', 'open')->assertJsonPath('items_count', 2)
            ->assertJsonPath('location.name', 'Branch A');
        $this->assertMatchesRegularExpression('/^ST-\d{6}$/', $res->json('number'));

        $this->start($t)->assertStatus(422);                    // نفس الموقع
        $this->start($t, 'owner', $t['b'])->assertCreated()->assertJsonPath('items_count', 0);   // موقع تاني

        $id = $res->json('id');
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/cancel")->assertOk();
        $this->start($t)->assertCreated();                      // بعد الإلغاء ينفع
    }

    public function test_category_scope_limits_the_item_list(): void
    {
        $t = $this->makeTenant();
        $other = $this->req($t, 'owner', 'post', '/api/lookups/categories', ['name' => 'Caps'])->assertCreated()->json('id');
        $this->start($t, 'owner', null, ['category_id' => $other])->assertCreated()->assertJsonPath('items_count', 0);
    }

    public function test_counting_modes_summary_and_filters(): void
    {
        $t = $this->makeTenant();
        $id = $this->start($t)->json('id');

        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 18]])->assertOk()
            ->assertJsonPath('summary.counted', 1)->assertJsonPath('summary.uncounted', 1)->assertJsonPath('summary.units_short', 2)->assertJsonPath('summary.units_over', 0);

        // add: مسح واحدة واحدة
        $this->countItems($t, $id, [['variant_id' => $t['v2'], 'quantity' => 1]], 'add')->assertOk();
        $this->countItems($t, $id, [['variant_id' => $t['v2'], 'quantity' => 2]], 'add')->assertOk()
            ->assertJsonPath('summary.units_short', 2)->assertJsonPath('summary.units_over', 1);     // v2: 3 معدود مقابل 2 في النظام

        $show = $this->req($t, 'owner', 'get', "/api/stocktakes/$id")->assertOk();
        $show->assertJsonCount(2, 'items')->assertJsonPath('summary.value_short', '80.00')->assertJsonPath('summary.value_over', '40.00');
        $row = collect($show->json('items'))->firstWhere('variant.id', $t['v1']);
        $this->assertSame(20, $row['system_quantity']);
        $this->assertSame(18, $row['counted_quantity']);
        $this->assertSame(-2, $row['difference']);

        $this->req($t, 'owner', 'get', "/api/stocktakes/$id?only=differences")->assertJsonCount(2, 'items');
        $this->req($t, 'owner', 'get', "/api/stocktakes/$id?only=uncounted")->assertJsonCount(0, 'items');
        $this->req($t, 'owner', 'get', "/api/stocktakes/$id?search=" . ProductBarcode::of($t['v2']))->assertJsonCount(1, 'items');

        // عدّ صنف مش في القايمة (رصيده صفر) بيتضاف
        $new = $this->req($t, 'owner', 'post', '/api/products', ['name' => 'Cap', 'code' => 'C1', 'sale_price' => 50])->assertCreated()->json('variants.0.id');
        $this->countItems($t, $id, [['variant_id' => $new, 'quantity' => 4]])->assertOk()->assertJsonPath('summary.items', 3)->assertJsonPath('summary.units_over', 5);
    }

    public function test_apply_adjusts_stock_by_the_counted_difference_and_is_final(): void
    {
        $t = $this->makeTenant();
        $id = $this->start($t)->json('id');
        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 18]])->assertOk();

        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/apply")->assertOk()
            ->assertJsonPath('status', 'applied')->assertJsonPath('lines_adjusted', 1)->assertJsonPath('units_short', 2);

        $this->assertSame(18, $this->qty('branch', $t['a'], $t['v1']));
        $this->assertSame(2, $this->qty('branch', $t['a'], $t['v2']));      // مش معدود = متساب
        $this->assertSame(1, DB::table('stock_movements')->where('type', 'stocktake')->where('variant_id', $t['v1'])->where('quantity_change', -2)->count());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('event', 'stocktake_applied')->count());

        $show = $this->req($t, 'owner', 'get', "/api/stocktakes/$id")->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('summary.units_short', 2);
        $row = collect($show->json('items'))->firstWhere('variant.id', $t['v1']);
        $this->assertSame(-2, $row['difference']);

        // نهائي
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/apply")->assertStatus(422);
        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 1]])->assertStatus(422);
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/cancel")->assertStatus(422);
        $this->assertSame(18, $this->qty('branch', $t['a'], $t['v1']));
    }

    public function test_uncounted_items_can_be_zeroed_for_a_full_stocktake(): void
    {
        $t = $this->makeTenant();
        $id = $this->start($t)->json('id');
        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 20]])->assertOk();

        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/apply", ['uncounted' => 'zero'])->assertOk()->assertJsonPath('units_short', 2);
        $this->assertSame(20, $this->qty('branch', $t['a'], $t['v1']));
        $this->assertSame(0, $this->qty('branch', $t['a'], $t['v2']));
    }

    public function test_sales_after_counting_are_preserved(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $id = $this->start($t)->json('id');

        // اتباع 3 قبل العدّ → النظام 17، والعدّ الفعلي 17 → مفيش فرق
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 3]], 300)->assertCreated();
        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 17]])->assertOk()->assertJsonPath('summary.units_short', 0);

        // اتباع 2 بعد العدّ ومش مسجّل في الجرد → لازم يفضل محسوب
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 2]], 200)->assertCreated();
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/apply")->assertOk()->assertJsonPath('lines_adjusted', 0);
        $this->assertSame(15, $this->qty('branch', $t['a'], $t['v1']));

        // وجرد تاني: عدّ بعد بيع، فرق حقيقي -1
        $id2 = $this->start($t)->json('id');
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();     // النظام 14
        $this->countItems($t, $id2, [['variant_id' => $t['v1'], 'quantity' => 13]])->assertOk();               // الفعلي 13
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();     // النظام 13 (بعد العدّ)
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id2/apply")->assertOk()->assertJsonPath('units_short', 1);
        $this->assertSame(12, $this->qty('branch', $t['a'], $t['v1']));
    }

    public function test_permissions_locations_and_tenants(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');

        $this->start($t, 'cashier')->assertForbidden();                       // مفيش inventory.count
        $this->start($t, 'manager', $t['b'])->assertForbidden();              // فرع مش بتاعه

        $id = $this->start($t, 'manager')->assertCreated()->json('id');       // المدير يبدأ ويعد على فرعه
        $this->countItems($t, $id, [['variant_id' => $t['v1'], 'quantity' => 19]], 'set', 'manager')->assertOk();
        $this->req($t, 'manager', 'post', "/api/stocktakes/$id/apply")->assertForbidden();   // الاعتماد محتاج inventory.adjust

        // المدير ما يشوفش القيم المالية
        $this->assertArrayNotHasKey('value_short', $this->req($t, 'manager', 'get', "/api/stocktakes/$id")->json('summary'));

        // عزل بين العملاء
        $this->req($u, 'owner', 'get', "/api/stocktakes/$id")->assertNotFound();
        $this->countItems($u, $id, [['variant_id' => $u['v1'], 'quantity' => 1]])->assertNotFound();
        $this->req($u, 'owner', 'post', "/api/stocktakes/$id/apply")->assertNotFound();

        // صنف من عميل تاني مرفوض
        $this->countItems($t, $id, [['variant_id' => $u['v1'], 'quantity' => 1]])->assertStatus(422);

        $this->req($t, 'cashier', 'get', '/api/stocktakes')->assertOk();     // عرض فقط (inventory.view) لكن مفيش مواقع مسموحة بالكتابة
        $this->req($t, 'owner', 'post', "/api/stocktakes/$id/apply")->assertOk();
        $this->assertSame(19, $this->qty('branch', $t['a'], $t['v1']));
    }
}

final class ProductBarcode
{
    public static function of(int $variantId): string
    {
        return (string) DB::table('product_variants')->where('id', $variantId)->value('barcode');
    }
}

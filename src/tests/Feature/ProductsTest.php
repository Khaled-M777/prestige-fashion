<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Barcode;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductsTest extends TestCase
{
    use RefreshDatabase;

    /** عميل بأدواره + أونر وكاشير + 3 مقاسات و2 ألوان وقسم */
    private function makeTenant(string $slug): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'currency' => 'EGP']);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $owner = User::forceCreate(['name' => 'Owner', 'email' => "owner@$slug.test", 'password' => 'password123', 'is_owner' => true]);
            $cashier = User::forceCreate(['name' => 'Cashier', 'email' => "cashier@$slug.test", 'password' => 'password123', 'is_owner' => false]);
            $cashier->assignRole('كاشير');

            $sizes = collect([['S', 1], ['M', 2], ['L', 3]])
                ->map(fn ($s) => Size::create(['name' => $s[0], 'code' => $s[0], 'sort_order' => $s[1]])->id)->all();
            $colors = collect([['BLK', 'أسود'], ['WHT', 'أبيض']])
                ->map(fn ($c) => Color::create(['name' => $c[1], 'code' => $c[0]])->id)->all();
            $category = Category::create(['name' => 'تيشرتات']);

            return [
                'tenant' => $tenant,
                'owner' => $owner->fresh(),
                'cashier' => $cashier->fresh(),
                'sizes' => $sizes,
                'colors' => $colors,
                'category' => $category->id,
            ];
        });
    }

    private function payload(array $t, array $extra = []): array
    {
        return array_merge([
            'name' => 'Basic Tee', 'code' => 'TS-1', 'category_id' => $t['category'],
            'sale_price' => 350, 'cost_price' => 200,
            'size_ids' => $t['sizes'], 'color_ids' => $t['colors'],
        ], $extra);
    }

    public function test_barcode_helper_produces_valid_ean13(): void
    {
        $this->assertSame('2000000000015', Barcode::ean13(1));
        $this->assertTrue(Barcode::isValidEan13(Barcode::ean13(12345)));
        $this->assertFalse(Barcode::isValidEan13('2000000000016'));
    }

    public function test_creating_a_product_generates_all_size_color_variants_with_unique_barcodes(): void
    {
        $t = $this->makeTenant('alpha');

        $res = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->assertCreated();

        $variants = collect($res->json('variants'));
        $this->assertCount(6, $variants); // 3 مقاسات × 2 ألوان
        $this->assertCount(6, $variants->pluck('barcode')->unique());
        $variants->each(fn ($v) => $this->assertTrue(Barcode::isValidEan13($v['barcode'])));
        $this->assertSame('P0001', $res->json('code'));
        $this->assertSame('P0001-S-BLK', $variants->firstWhere('sku', 'P0001-S-BLK')['sku']);
    }

    public function test_product_without_sizes_or_colors_gets_one_variant(): void
    {
        $t = $this->makeTenant('alpha');

        $res = $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/products', ['name' => 'Belt', 'code' => 'BL-1', 'sale_price' => 99])
            ->assertCreated();

        $this->assertCount(1, $res->json('variants'));
        $this->assertSame('P0001', $res->json('variants.0.sku'));
    }

    public function test_cashier_cannot_create_products(): void
    {
        $t = $this->makeTenant('alpha');

        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/products', $this->payload($t))->assertStatus(403);
    }

    public function test_cashier_finds_variant_by_barcode_without_seeing_cost(): void
    {
        $t = $this->makeTenant('alpha');
        $created = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->json();
        $barcode = $created['variants'][0]['barcode'];

        $res = $this->actingAs($t['cashier'], 'sanctum')->getJson('/api/variants/search?q=' . $barcode)->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame($barcode, $res->json('data.0.barcode'));
        $this->assertArrayNotHasKey('cost_price', $res->json('data.0'));

        $ownerRes = $this->actingAs($t['owner'], 'sanctum')->getJson('/api/variants/search?q=' . $barcode)->assertOk();
        $this->assertArrayHasKey('cost_price', $ownerRes->json('data.0'));
    }

    public function test_search_by_name_returns_matching_variants(): void
    {
        $t = $this->makeTenant('alpha');
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->assertCreated();

        $res = $this->actingAs($t['cashier'], 'sanctum')->getJson('/api/variants/search?q=basic')->assertOk();

        $this->assertCount(6, $res->json('data'));
    }

    public function test_products_are_isolated_between_tenants(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $created = $this->actingAs($a['owner'], 'sanctum')->postJson('/api/products', $this->payload($a))->json();

        $this->actingAs($b['owner'], 'sanctum')->getJson('/api/products/' . $created['id'])->assertStatus(404);
        $this->assertCount(0, $this->actingAs($b['owner'], 'sanctum')->getJson('/api/products')->json('data'));

        // باركود alpha ما يتلقاش من beta
        $barcode = $created['variants'][0]['barcode'];
        $this->assertCount(0, $this->actingAs($b['owner'], 'sanctum')->getJson('/api/variants/search?q=' . $barcode)->json('data'));
    }

    public function test_product_code_is_generated_by_the_system_per_tenant_and_cannot_be_changed(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        // أي كود جاي من برا بيتجاهل، والسيستم بيعمل كود متسلسل لكل محل
        $p1 = $this->actingAs($a['owner'], 'sanctum')->postJson('/api/products', $this->payload($a))->assertCreated();
        $p2 = $this->actingAs($a['owner'], 'sanctum')->postJson('/api/products', $this->payload($a))->assertCreated();
        $pb = $this->actingAs($b['owner'], 'sanctum')->postJson('/api/products', $this->payload($b))->assertCreated();
        $this->assertSame(['P0001', 'P0002', 'P0001'], [$p1->json('code'), $p2->json('code'), $pb->json('code')]);

        // التعديل مابيغيرش الكود
        $this->actingAs($a['owner'], 'sanctum')->putJson('/api/products/' . $p1->json('id'), ['code' => 'HACK', 'name' => 'Renamed'])->assertOk();
        $this->assertSame('P0001', Product::withoutGlobalScopes()->find($p1->json('id'))->code);

        // لو فيه كود متاخد قبل كده (مثلاً من استيراد) بيتخطاه
        Product::withoutGlobalScopes()->forceCreate(['tenant_id' => $b['tenant']->id, 'name' => 'Old', 'code' => 'P0002', 'sale_price' => 1, 'cost_price' => 0]);
        $this->assertSame('P0003', $this->actingAs($b['owner'], 'sanctum')->postJson('/api/products', $this->payload($b))->json('code'));
    }

    public function test_cannot_use_sizes_or_categories_from_another_tenant(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $this->actingAs($a['owner'], 'sanctum')
            ->postJson('/api/products', $this->payload($a, ['size_ids' => $b['sizes']]))
            ->assertStatus(422);

        $this->actingAs($a['owner'], 'sanctum')
            ->postJson('/api/products', $this->payload($a, ['category_id' => $b['category']]))
            ->assertStatus(422);
    }

    public function test_duplicate_variant_combination_is_rejected(): void
    {
        $t = $this->makeTenant('alpha');
        $created = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->json();

        $this->actingAs($t['owner'], 'sanctum')
            ->postJson("/api/products/{$created['id']}/variants", ['size_id' => $t['sizes'][0], 'color_id' => $t['colors'][0]])
            ->assertStatus(422);
    }

    public function test_deleted_variant_can_be_added_again_and_keeps_its_barcode(): void
    {
        $t = $this->makeTenant('alpha');
        $created = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->json();
        $v = $created['variants'][0];

        $this->actingAs($t['owner'], 'sanctum')->deleteJson("/api/variants/{$v['id']}")->assertOk();
        $again = $this->actingAs($t['owner'], 'sanctum')
            ->postJson("/api/products/{$created['id']}/variants", ['size_id' => $v['size']['id'] ?? $t['sizes'][0], 'color_id' => $v['color']['id'] ?? $t['colors'][0], 'sale_price' => 222])
            ->assertCreated();

        $this->assertSame($v['id'], $again->json('id'));
        $this->assertSame($v['barcode'], $again->json('barcode'));
        $this->assertEquals(222.0, (float) $again->json('sale_price'));
    }

    public function test_variant_price_override_is_used_in_search(): void
    {
        $t = $this->makeTenant('alpha');
        $created = $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/products', ['name' => 'Jacket', 'code' => 'JK-1', 'sale_price' => 350])->json();

        $new = $this->actingAs($t['owner'], 'sanctum')
            ->postJson("/api/products/{$created['id']}/variants", ['size_id' => $t['sizes'][0], 'sale_price' => 400])
            ->assertCreated();

        $base = $this->actingAs($t['cashier'], 'sanctum')
            ->getJson('/api/variants/search?q=' . $created['variants'][0]['barcode'])->json('data.0.sale_price');
        $over = $this->actingAs($t['cashier'], 'sanctum')
            ->getJson('/api/variants/search?q=' . $new->json('barcode'))->json('data.0.sale_price');

        $this->assertEquals(350.0, (float) $base);
        $this->assertEquals(400.0, (float) $over);
    }

    public function test_size_in_use_cannot_be_deleted(): void
    {
        $t = $this->makeTenant('alpha');
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->assertCreated();

        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/lookups/sizes/' . $t['sizes'][0])->assertStatus(422);
    }

    public function test_label_sheet_contains_barcode_svg_name_and_price(): void
    {
        $t = $this->makeTenant('alpha');
        $created = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', $this->payload($t))->json();
        $variantId = $created['variants'][0]['id'];

        $res = $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/labels', ['items' => [['variant_id' => $variantId, 'copies' => 2]]])
            ->assertOk();

        $html = $res->getContent();
        $this->assertSame(2, substr_count($html, 'class="label"'));
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('Basic Tee', $html);
        $this->assertStringContainsString('350.00 EGP', $html);
    }

    public function test_cannot_print_labels_for_another_tenants_variant(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');
        $created = $this->actingAs($a['owner'], 'sanctum')->postJson('/api/products', $this->payload($a))->json();

        $this->actingAs($b['owner'], 'sanctum')
            ->postJson('/api/labels', ['items' => [['variant_id' => $created['variants'][0]['id']]]])
            ->assertStatus(422);
    }

    public function test_product_can_be_created_with_selected_size_color_combinations_only(): void
    {
        $t = $this->makeTenant('alpha');
        [$s, $m, $l] = $t['sizes'];
        [$black, $white] = $t['colors'];

        // S و M بالأسود والأبيض، لكن L بالأسود بس
        $res = $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/products', [
                'name' => 'Polo', 'code' => 'PL-1', 'sale_price' => 300,
                'variants' => [
                    ['size_id' => $s, 'color_id' => $black],
                    ['size_id' => $s, 'color_id' => $white],
                    ['size_id' => $m, 'color_id' => $black],
                    ['size_id' => $m, 'color_id' => $white],
                    ['size_id' => $l, 'color_id' => $black],
                ],
            ])
            ->assertCreated();

        $variants = collect($res->json('variants'));
        $this->assertCount(5, $variants);
        $this->assertCount(5, $variants->pluck('barcode')->unique());
        $this->assertNull($variants->first(fn ($v) => $v['size']['id'] === $l && $v['color']['id'] === $white));
    }

    public function test_duplicate_combination_in_the_same_request_creates_nothing(): void
    {
        $t = $this->makeTenant('alpha');

        $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/products', [
                'name' => 'Polo', 'code' => 'PL-1', 'sale_price' => 300,
                'variants' => [
                    ['size_id' => $t['sizes'][0], 'color_id' => $t['colors'][0]],
                    ['size_id' => $t['sizes'][0], 'color_id' => $t['colors'][0]],
                ],
            ])
            ->assertStatus(422);

        $this->assertSame(0, $this->actingAs($t['owner'], 'sanctum')->getJson('/api/products')->json('meta.total'));
    }
}

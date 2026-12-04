<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Color;
use App\Models\Product;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** إدارة الأقسام والمقاسات والألوان: إضافة / تعديل / إيقاف / ترتيب / حذف ونقل */
class LookupsTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(string $slug): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'currency' => 'EGP']);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $owner = User::forceCreate(['name' => 'Owner', 'email' => "owner@$slug.test", 'password' => 'password123', 'is_owner' => true]);
            $cashier = User::forceCreate(['name' => 'Cashier', 'email' => "cashier@$slug.test", 'password' => 'password123', 'is_owner' => false]);
            $cashier->assignRole('كاشير');

            return [
                'tenant' => $tenant,
                'owner' => $owner->fresh(),
                'cashier' => $cashier->fresh(),
                'S' => Size::create(['name' => 'S', 'code' => 'S', 'sort_order' => 1])->id,
                'M' => Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 2])->id,
                'L' => Size::create(['name' => 'L', 'code' => 'L', 'sort_order' => 3])->id,
                'BLK' => Color::create(['name' => 'أسود', 'code' => 'BLK'])->id,
                'cat' => Category::create(['name' => 'تيشرتات'])->id,
            ];
        });
    }

    private function as(array $t, string $who = 'owner')
    {
        return $this->actingAs($t[$who], 'sanctum');
    }

    private function product(array $t, string $code = 'TS-1'): int
    {
        return $this->as($t)->postJson('/api/products', [
            'name' => 'Tee ' . $code, 'code' => $code, 'category_id' => $t['cat'],
            'sale_price' => 300, 'cost_price' => 150,
            'size_ids' => [$t['S'], $t['M']], 'color_ids' => [$t['BLK']],
        ])->assertCreated()->json('id');
    }

    public function test_add_with_auto_code_unique_names_and_usage_counts(): void
    {
        $t = $this->makeTenant('alpha');

        $xxl = $this->as($t)->postJson('/api/lookups/sizes', ['name' => 'xxl'])->assertCreated();
        $this->assertSame('XXL', $xxl->json('code'));
        $this->assertSame(4, $xxl->json('sort_order')); // بيتحط في الآخر

        $olive = $this->as($t)->postJson('/api/lookups/colors', ['name' => 'زيتي', 'hex' => '#556B2F'])->assertCreated();
        $this->assertSame('C1', $olive->json('code'));
        $this->as($t)->postJson('/api/lookups/colors', ['name' => 'كحلي'])->assertCreated()->assertJsonPath('code', 'C2');

        // اسم أو كود متكرر
        $this->as($t)->postJson('/api/lookups/colors', ['name' => 'زيتي'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($t)->postJson('/api/lookups/sizes', ['name' => 'Medium 2', 'code' => 'M'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->as($t)->postJson('/api/lookups/sizes', ['name' => 'M'])->assertStatus(422); // الاسم موجود
        $this->as($t)->postJson('/api/lookups/sizes', ['name' => 'Bad', 'code' => 'ل'])->assertStatus(422);
        $this->as($t)->postJson('/api/lookups/colors', ['name' => 'غلط', 'hex' => 'red'])->assertStatus(422);

        $this->product($t);
        $sizes = collect($this->as($t)->getJson('/api/lookups/sizes?counts=1')->assertOk()->json());
        $this->assertSame(1, $sizes->firstWhere('id', $t['S'])['products_count']);
        $this->assertSame(0, $sizes->firstWhere('id', $t['L'])['products_count']);
        $cats = collect($this->as($t)->getJson('/api/lookups/categories?counts=1')->json());
        $this->assertSame(1, $cats->firstWhere('id', $t['cat'])['products_count']);

        // الكاشير يشوف بس مايعدلش
        $this->as($t, 'cashier')->postJson('/api/lookups/sizes', ['name' => 'XS'])->assertForbidden();
    }

    public function test_edit_disable_and_reorder_touch_products_for_the_website(): void
    {
        $t = $this->makeTenant('alpha');
        $pid = $this->product($t);

        Carbon::setTestNow(now()->addHour());
        $this->as($t)->putJson('/api/lookups/colors/' . $t['BLK'], ['name' => 'أسود فحمي', 'hex' => '#111111'])->assertOk()
            ->assertJsonPath('name', 'أسود فحمي')->assertJsonPath('hex', '#111111');
        $touched = app(CurrentTenant::class)->runAs($t['tenant'], fn () => Product::find($pid)->updated_at);
        $this->assertTrue($touched->greaterThan(now()->subMinutes(5)), 'المنتج لازم يتعلّم إنه اتغير عشان الموقع');

        // الترتيب
        $order = $this->as($t)->postJson('/api/lookups/sizes/reorder', ['ids' => [$t['L'], $t['M'], $t['S']]])->assertOk()->json();
        $this->assertSame([$t['L'], $t['M'], $t['S']], array_column($order, 'id'));
        $this->as($t)->postJson('/api/lookups/sizes/reorder', ['ids' => [$t['L'], 999999]])->assertStatus(422);
        // الأقسام مالهاش ترتيب: المسار مرفوض (404 أو 405 حسب المسارات التانية)
        $this->assertContains($this->as($t)->postJson('/api/lookups/categories/reorder', ['ids' => [$t['cat']]])->status(), [404, 405]);

        // الإيقاف
        $this->as($t)->putJson('/api/lookups/sizes/' . $t['S'], ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->as($t)->putJson('/api/lookups/categories/' . $t['cat'], ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);

        Carbon::setTestNow();
    }

    public function test_delete_rules_for_sizes_colors_and_categories(): void
    {
        $t = $this->makeTenant('alpha');
        $pid = $this->product($t);

        // مقاس/لون مستخدم: مايتحذفش
        $this->as($t)->deleteJson('/api/lookups/sizes/' . $t['S'])->assertStatus(422)->assertJsonPath('code', 'in_use')->assertJsonPath('products_count', 1);
        $this->as($t)->deleteJson('/api/lookups/colors/' . $t['BLK'])->assertStatus(422)->assertJsonPath('code', 'in_use');
        // مش مستخدم: يتحذف
        $this->as($t)->deleteJson('/api/lookups/sizes/' . $t['L'])->assertOk();

        // قسم فيه منتجات: لازم تختار تنقلهم فين
        $this->as($t)->deleteJson('/api/lookups/categories/' . $t['cat'])->assertStatus(422)->assertJsonPath('products_count', 1);
        $other = $this->as($t)->postJson('/api/lookups/categories', ['name' => 'بولو'])->assertCreated()->json('id');
        $this->as($t)->deleteJson('/api/lookups/categories/' . $t['cat'], ['move_to' => $t['cat']])->assertStatus(422);
        $this->as($t)->deleteJson('/api/lookups/categories/' . $t['cat'], ['move_to' => $other])->assertOk()->assertJsonPath('moved', 1);
        $this->assertSame($other, app(CurrentTenant::class)->runAs($t['tenant'], fn () => Product::find($pid)->category_id));
        $this->assertNull(app(CurrentTenant::class)->runAs($t['tenant'], fn () => Category::find($t['cat'])));

        // بدون قسم
        $this->as($t)->deleteJson("/api/lookups/categories/$other", ['uncategorize' => true])->assertOk();
        $this->assertNull(app(CurrentTenant::class)->runAs($t['tenant'], fn () => Product::find($pid)->category_id));

        // أقسام فرعية ولفّة
        $men = $this->as($t)->postJson('/api/lookups/categories', ['name' => 'رجالي'])->assertCreated()->json('id');
        $shirts = $this->as($t)->postJson('/api/lookups/categories', ['name' => 'قمصان', 'parent_id' => $men])->assertCreated()->json('id');
        $this->as($t)->putJson("/api/lookups/categories/$men", ['parent_id' => $shirts])->assertStatus(422);
        $this->as($t)->deleteJson("/api/lookups/categories/$men")->assertStatus(422);
        $this->as($t)->deleteJson("/api/lookups/categories/$shirts")->assertOk();
        $this->as($t)->deleteJson("/api/lookups/categories/$men")->assertOk();
    }

    public function test_lookups_are_isolated_per_tenant(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        // نفس الاسم مسموح في محل تاني
        $this->as($b)->postJson('/api/lookups/sizes', ['name' => 'XL'])->assertCreated();
        $this->as($a)->postJson('/api/lookups/sizes', ['name' => 'XL'])->assertCreated();
        $this->as($b)->putJson('/api/lookups/sizes/' . $a['S'], ['name' => 'X'])->assertNotFound();
        $this->as($b)->postJson('/api/lookups/sizes/reorder', ['ids' => [$a['S']]])->assertStatus(422);
        $this->as($b)->deleteJson('/api/lookups/categories/' . $a['cat'])->assertNotFound();
        $this->product($a);
        $this->as($b)->getJson('/api/lookups/sizes?counts=1')->assertOk()->assertJsonPath('0.products_count', 0);
    }
}

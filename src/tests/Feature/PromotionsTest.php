<?php

namespace Tests\Feature;

use App\Services\PromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/**
 * العروض: خصم منتج/قسم، اشتري X وخد Y، خصم فاتورة، شحن مجاني، كوبونات وحدودها،
 * في الكاشير والموقع، وقاعدة "الأحسن للعميل بس" (من غير تجميع على نفس القطعة).
 */
class PromotionsTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    private function promo(array $t, array $data)
    {
        return $this->req($t, 'owner', 'post', '/api/promotions', array_merge(['name' => 'Promo', 'channel_pos' => true, 'channel_online' => true], $data));
    }

    private function storeKey(array $t): string
    {
        return $this->req($t, 'owner', 'post', '/api/online-settings/keys', ['name' => 'Website'])->assertCreated()->json('key');
    }

    private function store(string $key, string $method, string $url, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['X-Store-Key' => $key])->json($method, '/api/storefront/v1' . $url, $body);
    }

    /** منتج تاني في قسم تاني بسعر 300 (رصيد 10 في فرع A) */
    private function secondProduct(array $t): array
    {
        return app(\App\Support\CurrentTenant::class)->runAs($t['tenant'], function () use ($t) {
            $cat = \App\Models\Category::create(['name' => 'Hoodies']);
            $size = \App\Models\Size::first();
            $color = \App\Models\Color::first();
            $res = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', [
                'name' => 'Hoodie', 'code' => 'H1', 'category_id' => $cat->id, 'sale_price' => 300, 'cost_price' => 150,
                'size_ids' => [$size->id], 'color_ids' => [$color->id],
            ])->assertCreated();
            $v = $res->json('variants.0.id');
            $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/receive', [
                'location' => ['type' => 'branch', 'id' => $t['a']], 'items' => [['variant_id' => $v, 'quantity' => 10]],
            ])->assertCreated();

            return ['cat' => $cat->id, 'product' => $res->json('id'), 'v' => $v];
        });
    }

    public function test_category_discount_bxgy_and_best_offer_only(): void
    {
        $t = $this->makeTenant('alpha');
        $h = $this->secondProduct($t);

        // 20% على التيشرتات + اشتري 2 وخد 1 مجاناً على كل حاجة
        $this->promo($t, ['name' => 'Tees 20', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 20, 'scope' => 'categories', 'category_ids' => [$t['cat']]])->assertCreated();
        $this->promo($t, ['name' => 'B2G1', 'type' => 'bxgy', 'scope' => 'all', 'buy_qty' => 2, 'get_qty' => 1, 'get_percent' => 100])->assertCreated();

        $this->open($t, 'cashier', $t['a']);
        // 3 تيشرت (100) + هودي (300): الترتيب من الأغلى: هودي، تيشرت، تيشرت | تيشرت → المجموعة الأولى أرخص قطعة (تيشرت 100) ببلاش
        // الباقي: تيشرتين عليهم 20% (20 لكل واحد). مفيش قطعة عليها عرضين.
        $prev = $this->req($t, 'cashier', 'post', '/api/pos/promotions', ['items' => [['variant_id' => $t['v1'], 'quantity' => 3], ['variant_id' => $h['v'], 'quantity' => 1]]])->assertOk();
        $this->assertSame('140.00', $prev->json('discount'));   // 100 + 20 + 20
        $this->assertSame('140.00', $prev->json('lines.0.discount'));
        $this->assertSame('0.00', $prev->json('lines.1.discount'));

        $sale = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 3], ['variant_id' => $h['v'], 'quantity' => 1]], 460)->assertCreated();
        $sale->assertJsonPath('subtotal', '600.00')->assertJsonPath('discount_total', '140.00')->assertJsonPath('total', '460.00');
        $this->assertCount(2, $sale->json('promotions'));
        $this->assertSame(2, DB::table('promotion_redemptions')->where('sale_id', $sale->json('id'))->count());

        // الكاشير (من غير صلاحية خصم) العروض شغالة عادي، بس الخصم اليدوي ممنوع
        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1, 'discount' => 5]], 100)->assertForbidden();
    }

    public function test_order_discount_threshold_coupon_limits_and_void_releases(): void
    {
        $t = $this->makeTenant('alpha');
        $this->promo($t, ['name' => '200 off over 1000', 'type' => 'order_discount', 'value_type' => 'fixed', 'value' => 200, 'min_subtotal' => 1000])->assertCreated();
        $this->promo($t, ['name' => 'SAMY10', 'type' => 'order_discount', 'value_type' => 'percent', 'value' => 10, 'code' => 'samy10', 'usage_limit' => 1, 'max_discount' => 50])->assertCreated()->json('id');

        $this->open($t, 'owner', $t['a']);
        // تحت الحد: مفيش خصم تلقائي
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 2]], 200)->assertCreated()->assertJsonPath('total', '200.00');
        // فوق الحد: 200 خصم
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 10]], 800)->assertCreated()->assertJsonPath('total', '800.00');

        // كوبون غلط = رسالة واضحة
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['coupon' => 'NOPE'])->assertStatus(422)->assertJsonPath('message', 'الكود ده مش موجود.');
        // كوبون صح: 10% بحد أقصى 50 → على 300 = 30
        $s = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 3]], 270, ['coupon' => 'Samy10'])->assertCreated()
            ->assertJsonPath('total', '270.00')->assertJsonPath('coupon', 'SAMY10');
        // اتستخدم مرة (الحد 1)
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['coupon' => 'SAMY10'])->assertStatus(422)->assertJsonPath('message', 'الكود ده خلص.');
        // إلغاء الفاتورة بيرجّع الكوبون
        $this->req($t, 'owner', 'post', '/api/sales/' . $s->json('id') . '/void', ['reason' => 'test'])->assertOk();
        $this->req($t, 'owner', 'post', '/api/pos/promotions', ['items' => [['variant_id' => $t['v1'], 'quantity' => 1]], 'coupon' => 'SAMY10'])
            ->assertOk()->assertJsonPath('coupon.valid', true)->assertJsonPath('coupon.applied', true)->assertJsonPath('order_discount', '10.00');
    }

    public function test_channels_dates_branches_and_permissions(): void
    {
        $t = $this->makeTenant('alpha');
        // للموقع بس
        $this->promo($t, ['name' => 'Web only', 'type' => 'item_discount', 'value_type' => 'fixed', 'value' => 30, 'scope' => 'all', 'channel_pos' => false])->assertCreated();
        // لفرع B بس
        $this->promo($t, ['name' => 'B only', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 50, 'scope' => 'all', 'branch_ids' => [$t['b']]])->assertCreated();
        // لسه مابدأش
        $this->promo($t, ['name' => 'Later', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 90, 'scope' => 'all', 'starts_at' => now()->addDay()->toIso8601String()])->assertCreated();

        $this->open($t, 'owner', $t['a']);
        $this->req($t, 'owner', 'post', '/api/pos/promotions', ['items' => [['variant_id' => $t['v1'], 'quantity' => 1]]])->assertOk()->assertJsonPath('discount', '0.00');

        // التحقق من الفورم
        $this->promo($t, ['name' => 'x', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 150, 'scope' => 'all'])->assertStatus(422);
        $this->promo($t, ['name' => 'x', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 10, 'scope' => 'categories', 'category_ids' => []])->assertStatus(422);
        $this->promo($t, ['name' => 'x', 'type' => 'bxgy', 'scope' => 'all'])->assertStatus(422)->assertJsonValidationErrors(['buy_qty', 'get_qty', 'get_percent']);
        $this->promo($t, ['name' => 'x', 'type' => 'order_discount', 'value_type' => 'fixed', 'value' => 5, 'code' => 'bad code'])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // الكاشير مايقدرش يدير العروض
        $this->req($t, 'cashier', 'get', '/api/promotions')->assertForbidden();
        $this->req($t, 'cashier', 'post', '/api/promotions', ['name' => 'x', 'type' => 'free_shipping', 'min_subtotal' => 0])->assertForbidden();
        $list = $this->req($t, 'owner', 'get', '/api/promotions')->assertOk();
        $this->assertSame(['active', 'active', 'scheduled'], collect($list->json('data'))->sortBy('id')->pluck('state')->values()->all());
    }

    public function test_website_price_order_coupon_free_shipping_and_cancel(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->storeKey($t);
        $this->promo($t, ['name' => 'Tees 10', 'label' => 'خصم 10%', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 10, 'scope' => 'products', 'product_ids' => [DB::table('product_variants')->where('id', $t['v1'])->value('product_id')]])->assertCreated();
        $this->promo($t, ['name' => 'Free ship', 'type' => 'free_shipping', 'min_subtotal' => 200])->assertCreated();
        $this->promo($t, ['name' => 'WELCOME', 'type' => 'order_discount', 'value_type' => 'fixed', 'value' => 25, 'code' => 'WELCOME', 'per_customer_limit' => 1, 'channel_pos' => false])->assertCreated();

        $this->store($key, 'get', '/promotions')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('has_coupons', true);

        $p = $this->store($key, 'post', '/cart/price', ['items' => [['variant_id' => $t['v1'], 'quantity' => 3]], 'coupon' => 'welcome', 'phone' => '01012345678'])->assertOk();
        $p->assertJsonPath('subtotal', '300.00')->assertJsonPath('item_discount', '30.00')->assertJsonPath('order_discount', '25.00')
            ->assertJsonPath('free_shipping', true)->assertJsonPath('coupon.applied', true);

        $order = [
            'external_id' => 'SM-1', 'customer' => ['name' => 'Mona', 'phone' => '+201012345678', 'address' => '10 St'],
            'items' => [['variant_id' => $t['v1'], 'quantity' => 3]], 'shipping_fee' => 50, 'coupon' => 'WELCOME', 'payment' => ['method' => 'cod'],
        ];
        $res = $this->store($key, 'post', '/orders', $order)->assertCreated();
        // الأرقام بتتقارن كقيمة (Postgres بيرجعها نص "55.00" وsqlite رقم 55)
        foreach (['subtotal' => 300, 'discount' => 55, 'shipping_fee' => 0, 'total' => 245, 'items.0.discount' => 55] as $k => $v) {
            $this->assertEquals($v, (float) $res->json($k), $k);
        }
        $res->assertJsonPath('coupon', 'WELCOME');

        // نفس العميل (نفس الموبايل بصيغة تانية) مايقدرش يستخدم الكوبون تاني
        $this->store($key, 'post', '/orders', array_merge($order, ['external_id' => 'SM-2', 'customer' => ['name' => 'Mona', 'phone' => '01012345678', 'address' => '10 St']]))
            ->assertStatus(422)->assertJsonPath('code', 'coupon_invalid');
        // الكوبون مش للفروع
        $this->open($t, 'owner', $t['a']);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 90, ['coupon' => 'WELCOME'])->assertStatus(422)->assertJsonPath('message', 'الكود ده للموقع بس.');

        // إلغاء الطلب من الموقع بيرجّع الكوبون للعميل
        $this->store($key, 'post', '/orders/SM-1/cancel', ['reason' => 'x'])->assertOk();
        $this->store($key, 'post', '/cart/price', ['items' => [['variant_id' => $t['v1'], 'quantity' => 1]], 'coupon' => 'WELCOME', 'phone' => '01012345678'])
            ->assertOk()->assertJsonPath('coupon.valid', true);
    }

    public function test_allocation_and_rounding(): void
    {
        $svc = app(PromotionService::class);
        $this->assertSame([0 => 33, 1 => 33, 2 => 34], $svc->allocate([0 => 1000, 1 => 1000, 2 => 1000], 100));
        $this->assertSame([0 => 0, 1 => 500], $svc->allocate([0 => 0, 1 => 800], 500));
    }

    public function test_bundle_promotion_applies_when_all_products_are_in_the_cart(): void
    {
        $t = $this->makeTenant('alpha');
        $h = $this->secondProduct($t);
        $tee = \App\Models\ProductVariant::withoutGlobalScopes()->find($t['v1'])->product_id;

        // الباكدج لازم منتجين على الأقل
        $this->promo($t, ['name' => 'Bad', 'type' => 'bundle', 'value_type' => 'price', 'value' => 350, 'product_ids' => [$tee]])->assertStatus(422);

        // تيشرت (100) + هودي (300) الطقم بـ 350، و 20% على التيشرتات لوحدهم
        $this->promo($t, ['name' => 'Set', 'type' => 'bundle', 'value_type' => 'price', 'value' => 350, 'product_ids' => [$tee, $h['product']]])->assertCreated();
        $this->promo($t, ['name' => 'Tees 20', 'type' => 'item_discount', 'value_type' => 'percent', 'value' => 20, 'scope' => 'categories', 'category_ids' => [$t['cat']]])->assertCreated();
        $this->open($t, 'cashier', $t['a']);

        // تيشرت لوحده: خصم التيشرت بس
        $this->req($t, 'cashier', 'post', '/api/pos/promotions', ['items' => [['variant_id' => $t['v1'], 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('discount', '20.00');

        // 2 تيشرت + هودي: طقم واحد (خصم 50 متوزع 12.50 + 37.50) + التيشرت التاني عليه 20%
        $prev = $this->req($t, 'cashier', 'post', '/api/pos/promotions', ['items' => [['variant_id' => $t['v1'], 'quantity' => 2], ['variant_id' => $h['v'], 'quantity' => 1]]])->assertOk();
        $this->assertSame('70.00', $prev->json('discount'));
        $this->assertSame('32.50', $prev->json('lines.0.discount'));
        $this->assertSame('37.50', $prev->json('lines.1.discount'));

        $sale = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 2], ['variant_id' => $h['v'], 'quantity' => 1]], 430)->assertCreated();
        $sale->assertJsonPath('subtotal', '500.00')->assertJsonPath('discount_total', '70.00')->assertJsonPath('total', '430.00');
        $this->assertSame(2, DB::table('promotion_redemptions')->where('sale_id', $sale->json('id'))->count());
    }
}

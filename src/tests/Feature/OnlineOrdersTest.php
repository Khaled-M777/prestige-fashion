<?php

namespace Tests\Feature;

use App\Services\OnlineOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class OnlineOrdersTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    protected function tearDown(): void
    {
        OnlineOrderService::$resolver = null;
        parent::tearDown();
    }

    private function key(array $t): string
    {
        return $this->req($t, 'owner', 'post', '/api/online-settings/keys', ['name' => 'Website'])->assertCreated()->json('key');
    }

    private function store(string $key, string $method, string $url, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['X-Store-Key' => $key])->json($method, '/api/storefront/v1' . $url, $body);
    }

    private function order(string $ext, array $items, array $extra = []): array
    {
        return array_merge([
            'external_id' => $ext,
            'customer' => ['name' => 'Mona', 'phone' => '01000000000', 'city' => 'Cairo', 'address' => '10 Street'],
            'items' => $items,
            'shipping_fee' => 50,
            'payment' => ['method' => 'cod'],
        ], $extra);
    }

    public function test_keys_are_secret_scoped_and_revocable(): void
    {
        $t = $this->makeTenant('alpha');
        $other = $this->makeTenant('beta');
        $key = $this->key($t);
        $this->assertStringStartsWith('sk_live_', $key);
        $this->assertFalse(DB::table('store_api_keys')->where('key_hash', $key)->exists()); // متخزن هاش بس

        $this->store('sk_live_' . str_repeat('wrong', 6), 'get', '/products')->assertUnauthorized();
        $this->store($key, 'get', '/products')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'T1');

        // مفتاح alpha مايشوفش منتجات beta
        $ids = collect($this->store($key, 'get', '/products')->json('data.0.variants'))->pluck('id');
        $this->assertNotContains($other['v1'], $ids);

        // الكاشير مالوش صلاحية على المفاتيح
        $this->req($t, 'cashier', 'post', '/api/online-settings/keys', ['name' => 'x'])->assertForbidden();

        $id = DB::table('store_api_keys')->value('id');
        $this->req($t, 'owner', 'delete', "/api/online-settings/keys/{$id}")->assertOk();
        $this->store($key, 'get', '/products')->assertUnauthorized();

        // متجر موقوف: المفتاح بيترفض
        $key2 = $this->key($t);
        $t['tenant']->update(['status' => 'suspended']);
        $this->store($key2, 'get', '/products')->assertForbidden();
    }

    public function test_available_stock_respects_online_branches_and_reservations(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);
        // رصيد في الفرع B كمان
        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => ['type' => 'branch', 'id' => $t['b']], 'items' => [['variant_id' => $t['v1'], 'quantity' => 5]]])->assertCreated();

        $avail = fn () => collect($this->store($key, 'get', '/stock')->assertOk()->json('data'))->pluck('available', 'variant_id');
        $this->assertSame(25, $avail()[$t['v1']]);
        $this->assertSame(2, $avail()[$t['v2']]);

        // الأونلاين من الفرع A بس
        $this->req($t, 'owner', 'put', '/api/online-settings', ['stock_branch_ids' => [$t['a']]])->assertOk();
        $this->assertSame(20, $avail()[$t['v1']]);

        // طلب جديد بيحجز الكمية
        $this->store($key, 'post', '/orders', $this->order('WEB-1', [['variant_id' => $t['v1'], 'quantity' => 3]]))->assertCreated();
        $this->assertSame(17, $avail()[$t['v1']]);
        $this->assertSame(20, $this->qty('branch', $t['a'], $t['v1'])); // لسه ماتخصمش من الفرع
    }

    public function test_create_order_uses_pos_prices_is_idempotent_and_checks_stock(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);
        $barcode = DB::table('product_variants')->where('id', $t['v1'])->value('barcode');

        $res = $this->store($key, 'post', '/orders', $this->order('WEB-1', [
            ['barcode' => $barcode, 'quantity' => 2], ['variant_id' => $t['v2'], 'quantity' => 1],
        ], ['discount' => 30]))->assertCreated();
        $res->assertJsonPath('status', 'new')->assertJsonPath('subtotal', '300.00')->assertJsonPath('total', '320.00')
            ->assertJsonPath('number', 'W-000001');

        // نفس الطلب تاني (الموقع بيعيد المحاولة) = نفس النتيجة، مفيش تكرار
        $this->store($key, 'post', '/orders', $this->order('WEB-1', [
            ['variant_id' => $t['v1'], 'quantity' => 2], ['variant_id' => $t['v2'], 'quantity' => 1],
        ], ['discount' => 30]))->assertOk()->assertJsonPath('number', 'W-000001');
        $this->assertSame(1, DB::table('online_orders')->count());

        // طلب تاني خالص بنفس الرقم (ترقيم الموقع رجع من الأول): يترفض عشان الموقع ياخد رقم جديد
        $this->store($key, 'post', '/orders', $this->order('WEB-1', [['variant_id' => $t['v1'], 'quantity' => 1]]))
            ->assertStatus(409)->assertJsonPath('code', 'external_id_conflict');
        $this->store($key, 'post', '/orders', array_merge($this->order('WEB-1', [
            ['variant_id' => $t['v1'], 'quantity' => 2], ['variant_id' => $t['v2'], 'quantity' => 1],
        ]), ['customer' => ['name' => 'Other', 'phone' => '01099999999', 'address' => 'x']]))->assertStatus(409);
        $this->assertSame(1, DB::table('online_orders')->count());

        // أكتر من المتاح (v2 متاح 2 وفيه 1 محجوز)
        $this->store($key, 'post', '/orders', $this->order('WEB-2', [['variant_id' => $t['v2'], 'quantity' => 2]]))
            ->assertStatus(422)->assertJsonPath('code', 'out_of_stock')->assertJsonPath('items.0.available', 1);

        // صنف مش موجود
        $this->store($key, 'post', '/orders', $this->order('WEB-3', [['barcode' => '000', 'quantity' => 1]]))->assertStatus(422);

        $this->store($key, 'get', '/orders/WEB-1')->assertOk()->assertJsonCount(2, 'items');
        $this->store($key, 'get', '/orders/NOPE')->assertNotFound();
    }

    public function test_lifecycle_ship_deducts_branch_stock_and_return_restocks(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);
        $this->store($key, 'post', '/orders', $this->order('WEB-1', [['variant_id' => $t['v1'], 'quantity' => 4]]))->assertCreated();
        $id = DB::table('online_orders')->value('id');

        // الكاشير مايشوفش الطلبات
        $this->req($t, 'cashier', 'get', '/api/online-orders')->assertForbidden();

        $this->req($t, 'manager', 'get', '/api/online-orders/counts')->assertOk()->assertJsonPath('new', 1);
        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');

        // الشحن محتاج فرع، والمدير مايقدرش يشحن من فرع مش بتاعه
        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/ship")->assertStatus(422);
        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/ship", ['branch_id' => $t['b']])->assertForbidden();

        $show = $this->req($t, 'manager', 'get', "/api/online-orders/{$id}")->assertOk();
        $a = collect($show->json('branches'))->firstWhere('id', $t['a']);
        $this->assertTrue($a['can_fulfill']);

        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/ship", ['branch_id' => $t['a']])->assertOk()->assertJsonPath('status', 'shipped');
        $this->assertSame(16, $this->qty('branch', $t['a'], $t['v1']));
        $this->assertTrue(DB::table('stock_movements')->where('type', 'online_order')->where('quantity_change', -4)->exists());

        // بعد الشحن: الإلغاء مرفوض (من الكاشير ومن الموقع)
        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/cancel")->assertStatus(422);
        $this->store($key, 'post', '/orders/WEB-1/cancel')->assertStatus(422);

        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/deliver", ['paid' => true])->assertOk()
            ->assertJsonPath('status', 'delivered')->assertJsonPath('payment_status', 'paid');

        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/return", ['reason' => 'مقاس'])->assertOk()->assertJsonPath('status', 'returned');
        $this->assertSame(20, $this->qty('branch', $t['a'], $t['v1']));
        $this->req($t, 'manager', 'post', "/api/online-orders/{$id}/return")->assertStatus(422);

        $events = collect($this->req($t, 'manager', 'get', "/api/online-orders/{$id}")->json('events'))->pluck('event')->all();
        $this->assertSame(['created', 'confirmed', 'shipped', 'delivered', 'returned'], $events);
    }

    public function test_cancel_before_shipping_releases_reservation(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);
        $this->store($key, 'post', '/orders', $this->order('WEB-1', [['variant_id' => $t['v2'], 'quantity' => 2]]))->assertCreated();
        $this->store($key, 'post', '/orders', $this->order('WEB-2', [['variant_id' => $t['v2'], 'quantity' => 1]]))->assertStatus(422);

        $this->store($key, 'post', '/orders/WEB-1/cancel', ['reason' => 'العميل غيّر رأيه'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->store($key, 'post', '/orders', $this->order('WEB-2', [['variant_id' => $t['v2'], 'quantity' => 1]]))->assertCreated();
        $this->assertSame(2, $this->qty('branch', $t['a'], $t['v2']));
    }

    public function test_status_changes_are_pushed_to_the_website_with_a_signature(): void
    {
        OnlineOrderService::$resolver = fn () => ['93.184.216.34'];
        Http::fake(['https://shop.example.com/*' => Http::response(['ok' => true])]);

        $t = $this->makeTenant('alpha');
        $key = $this->key($t);

        // روابط داخلية أو http مرفوضة
        $this->req($t, 'owner', 'put', '/api/online-settings', ['webhook_url' => 'http://shop.example.com/hook'])->assertStatus(422);
        $this->req($t, 'owner', 'put', '/api/online-settings', ['webhook_url' => 'https://localhost/hook'])->assertStatus(422);
        $this->req($t, 'owner', 'put', '/api/online-settings', ['webhook_url' => 'https://10.0.0.5/hook'])->assertStatus(422);

        $settings = $this->req($t, 'owner', 'put', '/api/online-settings', ['webhook_url' => 'https://shop.example.com/pos-webhook'])->assertOk();
        $secret = $settings->json('webhook_secret');
        $this->assertStringStartsWith('whsec_', $secret);
        // السر مش ظاهر في الإعدادات العامة اللي أي موظف بيشوفها
        $this->assertStringNotContainsString($secret, $this->req($t, 'cashier', 'get', '/api/settings')->getContent());

        $this->store($key, 'post', '/orders', $this->order('WEB-9', [['variant_id' => $t['v1'], 'quantity' => 1]]))->assertCreated();
        $id = DB::table('online_orders')->value('id');
        $this->req($t, 'owner', 'post', "/api/online-orders/{$id}/confirm")->assertOk()->assertJsonPath('webhook_status', 'ok');

        Http::assertSent(function (HttpRequest $r) use ($secret) {
            $body = $r->body();

            return $r->url() === 'https://shop.example.com/pos-webhook'
                && $r->header('X-POS-Signature')[0] === 'sha256=' . hash_hmac('sha256', $body, $secret)
                && json_decode($body, true)['order']['external_id'] === 'WEB-9'
                && json_decode($body, true)['order']['status'] === 'confirmed';
        });

        // الإرسال بيروح على نفس الـ IP اللي اتفحص (مفيش DNS rebinding بين الفحص والإرسال)
        $target = OnlineOrderService::publicTarget('https://shop.example.com/pos-webhook');
        $this->assertSame(['host' => 'shop.example.com', 'port' => 443, 'ip' => '93.184.216.34'], $target);
        $this->assertSame(['shop.example.com:443:93.184.216.34'], OnlineOrderService::pinnedHttp($target)->getOptions()['curl'][CURLOPT_RESOLVE]);
    }

    public function test_products_sync_includes_deactivated_items_when_incremental(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);
        $since = now()->subSecond()->toIso8601String();
        $this->travel(2)->seconds();

        $this->req($t, 'owner', 'put', "/api/variants/{$t['v2']}", ['is_active' => false])->assertOk();

        $res = $this->store($key, 'get', '/products?updated_since=' . urlencode($since))->assertOk();
        $this->assertCount(1, $res->json('data'));
        $v2 = collect($res->json('data.0.variants'))->firstWhere('id', $t['v2']);
        $this->assertFalse($v2['is_active']);
        $this->assertSame(0, $v2['available']);
    }

    public function test_website_reports_online_payment_and_campaign_source(): void
    {
        $t = $this->makeTenant('alpha');
        $key = $this->key($t);

        $this->store($key, 'post', '/orders', $this->order('SM-10001', [['variant_id' => $t['v1'], 'quantity' => 1]], [
            'payment' => ['method' => 'online', 'status' => 'pending'],
            'source' => 'facebook / hoodies-oct',
        ]))->assertCreated()->assertJsonPath('source', 'facebook / hoodies-oct')->assertJsonPath('payment_status', 'pending');

        // فشل: يتسجل في السجل بس
        $this->store($key, 'post', '/orders/SM-10001/payment', ['status' => 'failed'])->assertOk()->assertJsonPath('payment_status', 'pending');
        // اتدفع
        $this->store($key, 'post', '/orders/SM-10001/payment', ['status' => 'paid', 'reference' => 'paymob:123'])
            ->assertOk()->assertJsonPath('payment_status', 'paid')->assertJsonPath('payment_reference', 'paymob:123');
        // تكرار نفس الإشعار مايغيرش حاجة
        $this->store($key, 'post', '/orders/SM-10001/payment', ['status' => 'paid', 'reference' => 'other'])
            ->assertOk()->assertJsonPath('payment_reference', 'paymob:123');

        $this->store($key, 'post', '/orders/SM-10001/payment', ['status' => 'weird'])->assertStatus(422);
        $this->store($key, 'post', '/orders/NOPE/payment', ['status' => 'paid'])->assertNotFound();
        $this->assertSame(3, DB::table('online_order_events')->where('event', 'payment')->count());

        // بيظهر في شاشة الطلبات في الكاشير
        $this->app['auth']->forgetGuards();
        $this->req($t, 'owner', 'get', '/api/online-orders')->assertOk()->assertJsonPath('data.0.source', 'facebook / hoodies-oct');
    }
}

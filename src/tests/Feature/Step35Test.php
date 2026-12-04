<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/** العميل الإجباري، الاستبدال، الديفوهات، وملخص قيمة المخزون */
class Step35Test extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_required_customer_and_inline_new_customer(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['require_customer' => true]])->assertOk();
        $this->assertTrue($this->req($t, 'cashier', 'get', '/api/auth/me')->json('tenant.require_customer'));
        $this->open($t, 'cashier', $t['a']);

        // من غير عميل: مرفوض
        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertStatus(422)->assertJsonValidationErrors('customer_id');

        // عميل جديد من الكاشير (من غير صلاحية إدارة العملاء): بيتسجل ويتربط بالفاتورة
        $s1 = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['customer' => ['name' => 'Mona', 'phone' => '0101 234 5678']])->assertCreated();
        $this->assertSame('Mona', $s1->json('customer.name'));
        $this->assertSame('01012345678', $s1->json('customer.phone'));

        // نفس الرقم تاني: نفس العميل، مش عميل جديد
        $s2 = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['customer' => ['name' => 'Mona 2', 'phone' => '01012345678']])->assertCreated();
        $this->assertSame($s1->json('customer.id'), $s2->json('customer.id'));
        $this->assertSame(1, DB::table('customers')->where('tenant_id', $t['tenant']->id)->count());

        // بحث الكاشير عن العملاء
        $this->assertCount(1, $this->req($t, 'cashier', 'get', '/api/pos/customers?search=0101')->json('data'));
    }

    public function test_exchange_cheaper_and_more_expensive_with_cash_balance(): void
    {
        $t = $this->makeTenant();
        // منتج تاني أغلى (300)
        $exp = app(\App\Support\CurrentTenant::class)->runAs($t['tenant'], function () use ($t) {
            $res = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/products', ['name' => 'Jacket', 'sale_price' => 300, 'cost_price' => 120])->assertCreated();
            $v = $res->json('variants.0.id');
            $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/receive', ['location' => ['type' => 'branch', 'id' => $t['a']], 'items' => [['variant_id' => $v, 'quantity' => 5]]])->assertCreated();

            return $v;
        });

        $first = $this->req($t, 'manager', 'post', '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 100])->assertCreated()->json('id');
        $sale = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 2]], 200)->assertCreated();
        $line = $sale->json('items.0.id');
        $this->req($t, 'manager', 'post', "/api/shifts/$first/close", ['closing_cash' => 300])->assertOk();

        // يوم تاني / وردية تانية: استبدال تيشرت (100) بجاكت (300) على نفس الفاتورة، العميل يدفع الفرق 200 كاش
        $shift = $this->req($t, 'cashier', 'post', '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertCreated()->json('id');
        $ex = $this->req($t, 'manager', 'post', '/api/sales/' . $sale->json('id') . '/exchange', [
            'items' => [['sale_item_id' => $line, 'quantity' => 1]],
            'new_items' => [['variant_id' => $exp, 'quantity' => 1]],
            'method' => 'cash',
        ])->assertCreated();
        $this->assertSame($sale->json('id'), $ex->json('id'));            // نفس الفاتورة، مفيش فاتورة جديدة
        $this->assertSame($sale->json('number'), $ex->json('number'));
        $this->assertEquals(400, $ex->json('total'));                     // 100 + 300
        $this->assertEquals(200, $ex->json('exchange.difference'));
        $this->assertSame($shift, $ex->json('exchange.shift_id'));
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(19, $this->qty('branch', $t['a'], $t['v1']));  // 20 - 2 + 1
        $this->assertSame(4, $this->qty('branch', $t['a'], $exp));
        // الفرق دخل درج الوردية الجديدة، والوردية القديمة متتغيّرش
        $this->assertEquals(200, $this->req($t, 'cashier', 'get', '/api/shifts/current')->json('shift.expected_cash_now'));
        // فواتير الوردية الجديدة فيها الفاتورة القديمة معلّم عليها استبدال
        $list = $this->req($t, 'cashier', 'get', "/api/sales?shift_id=$shift")->json('data');
        $this->assertSame([$sale->json('id')], array_column($list, 'id'));
        $this->assertSame($shift, $list[0]['exchanges'][0]['shift_id']);

        // استبدال الجاكت (300) بتيشرت (100): الفرق 200 يرجع كاش من نفس الدرج
        $jacketLine = collect($ex->json('items'))->firstWhere('variant.id', $exp)['id'];
        $ex2 = $this->req($t, 'manager', 'post', '/api/sales/' . $sale->json('id') . '/exchange', [
            'items' => [['sale_item_id' => $jacketLine, 'quantity' => 1, 'defective' => true]],
            'new_items' => [['variant_id' => $t['v1'], 'quantity' => 1]],
        ])->assertCreated();
        $this->assertEquals(-200, $ex2->json('exchange.difference'));
        $this->assertEquals(200, $ex2->json('total'));
        $this->assertSame(4, $this->qty('branch', $t['a'], $exp));       // رجع وطلع على الديفوهات
        $this->assertEquals(0, $this->req($t, 'cashier', 'get', '/api/shifts/current')->json('shift.expected_cash_now'));

        // نفس السعر: مفيش فلوس
        $tLine = collect($ex2->json('items'))->firstWhere('variant.id', $t['v1'])['id'];
        $ex3 = $this->req($t, 'manager', 'post', '/api/sales/' . $sale->json('id') . '/exchange', [
            'items' => [['sale_item_id' => $tLine, 'quantity' => 1]],
            'new_items' => [['variant_id' => $t['v2'], 'quantity' => 1]],
        ])->assertCreated();
        $this->assertEquals(0, $ex3->json('exchange.difference'));
        $this->assertNull($ex3->json('exchange.method'));
        $this->assertCount(3, $ex3->json('exchanges'));

        // الإيصال فيه الاستبدالات، ومينفعش تتلغي فاتورة عليها استبدال
        $html = $this->req($t, 'cashier', 'get', '/api/sales/' . $sale->json('id') . '/receipt?format=html')->getContent();
        $this->assertStringContainsString('X-000001', $html);
        $this->req($t, 'owner', 'post', '/api/sales/' . $sale->json('id') . '/void', ['reason' => 'x'])->assertStatus(422);
    }

    public function test_defects_from_stock_and_from_returns_then_send_scrap_restock(): void
    {
        $t = $this->makeTenant();
        $sup = $this->req($t, 'owner', 'post', '/api/suppliers', ['name' => 'Factory'])->assertCreated()->json('id');
        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => ['type' => 'branch', 'id' => $t['a']], 'supplier_id' => $sup, 'items' => [['variant_id' => $t['v1'], 'quantity' => 5, 'unit_cost' => 40]]])->assertCreated();
        $balance = (float) DB::table('suppliers')->where('id', $sup)->value('balance');

        // 3 قطع بايظة من الرف
        $this->req($t, 'owner', 'post', '/api/defects', ['location' => ['type' => 'branch', 'id' => $t['a']], 'items' => [['variant_id' => $t['v1'], 'quantity' => 3]], 'note' => 'خياطة مفكوكة'])->assertCreated();
        $this->assertSame(22, $this->qty('branch', $t['a'], $t['v1'])); // 25 - 3

        // قطعة بايظة جاية من مرتجع عميل: مابترجعش للرف
        $this->open($t, 'manager', $t['a']);
        $sale = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();
        $this->req($t, 'manager', 'post', '/api/sales/' . $sale->json('id') . '/refund', ['refund_method' => 'cash', 'items' => [['sale_item_id' => $sale->json('items.0.id'), 'quantity' => 1, 'defective' => true]]])->assertCreated();
        $this->assertSame(21, $this->qty('branch', $t['a'], $t['v1']));

        $list = $this->req($t, 'owner', 'get', '/api/defects')->assertOk();
        $this->assertSame(4, $list->json('summary.pending_units'));
        $this->assertSame('160.00', $list->json('summary.pending_cost'));
        $ids = collect($list->json('data'))->pluck('id', 'source');

        // الـ 3 للمصنع مع خصم تمنهم من حساب المورد (3 × 40)
        $this->req($t, 'owner', 'post', '/api/defects/send', ['ids' => [$ids['stock']], 'supplier_id' => $sup, 'credit_supplier' => true])->assertOk()->assertJsonPath('credited', '120.00');
        $this->assertEqualsWithDelta($balance - 120, (float) DB::table('suppliers')->where('id', $sup)->value('balance'), 0.001);

        // مينفعش يتقفل مرتين
        $this->req($t, 'owner', 'post', '/api/defects/' . $ids['stock'] . '/scrap')->assertStatus(422);

        // قطعة المرتجع اتصلحت ورجعت للرف
        $this->req($t, 'owner', 'post', '/api/defects/' . $ids['return'] . '/restock')->assertOk();
        $this->assertSame(22, $this->qty('branch', $t['a'], $t['v1']));
        $this->assertSame(0, $this->req($t, 'owner', 'get', '/api/defects')->json('summary.pending_units'));

        // الكاشير يشوف بس، مايقدرش يسجّل
        $this->req($t, 'cashier', 'post', '/api/defects', ['location' => ['type' => 'branch', 'id' => $t['a']], 'items' => [['variant_id' => $t['v1'], 'quantity' => 1]]])->assertForbidden();
    }

    public function test_inventory_summary_values(): void
    {
        $t = $this->makeTenant();
        // فرع A: 20 + 2 = 22 قطعة، تكلفة 40 وبيع 100
        $s = $this->req($t, 'owner', 'get', '/api/inventory/summary')->assertOk();
        $s->assertJsonPath('total.units', 22)->assertJsonPath('total.variants', 2)
            ->assertJsonPath('total.cost_value', '880.00')->assertJsonPath('total.retail_value', '2200.00')
            ->assertJsonPath('total.profit', '1320.00');
        $this->assertEquals(60, $s->json('total.margin'));

        // الكاشير يشوف عدد القطع بس من غير أرقام مالية
        $c = $this->req($t, 'cashier', 'get', '/api/inventory/summary')->assertOk();
        $this->assertFalse($c->json('financial'));
        $this->assertNull($c->json('total.cost_value'));
        $this->assertSame(22, $c->json('total.units'));
    }
}

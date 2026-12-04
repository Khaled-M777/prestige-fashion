<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\CustomerTransaction;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use App\Support\Permissions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomersSuppliersExpensesTest extends TestCase
{
    use RefreshDatabase;

    /** سعر 100، تكلفة 40. فرع A: v1=20,v2=2 — فرع B: v1=20. المخزن فاضي. */
    private function makeTenant(string $slug = 'alpha'): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'currency' => 'EGP']);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $mk = fn ($name, $role = null, $owner = false) => tap(
                User::forceCreate(['name' => ucfirst($name), 'email' => "$name@$slug.test", 'password' => 'password123', 'is_owner' => $owner]),
                fn ($u) => $role ? $u->assignRole($role) : null
            );

            $owner = $mk('owner', null, true);
            $manager = $mk('manager', 'مدير فرع');
            $cashier = $mk('cashier', 'كاشير');

            $w = Warehouse::create(['name' => 'WH', 'code' => 'W1', 'is_main' => true]);
            $a = Branch::create(['name' => 'Branch A', 'code' => 'A']);
            $b = Branch::create(['name' => 'Branch B', 'code' => 'B']);
            $manager->branches()->attach($b->id);
            $cashier->branches()->attach($a->id);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $c2 = Color::create(['name' => 'White', 'code' => 'WHT']);
            $cat = Category::create(['name' => 'Tees']);

            $o = $owner->fresh();
            $res = $this->actingAs($o, 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100, 'cost_price' => 40,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id, $c2->id],
            ])->assertCreated();
            $v1 = $res->json('variants.0.id');
            $v2 = $res->json('variants.1.id');

            $recv = fn ($branch, $items) => $this->actingAs($o, 'sanctum')->postJson('/api/inventory/receive', [
                'location' => ['type' => 'branch', 'id' => $branch],
                'items' => $items,
            ])->assertCreated();
            $recv($a->id, [['variant_id' => $v1, 'quantity' => 20], ['variant_id' => $v2, 'quantity' => 2]]);
            $recv($b->id, [['variant_id' => $v1, 'quantity' => 20]]);

            return [
                'tenant' => $tenant, 'owner' => $o, 'manager' => $manager->fresh(), 'cashier' => $cashier->fresh(),
                'a' => $a->id, 'b' => $b->id, 'w' => $w->id, 'v1' => $v1, 'v2' => $v2,
            ];
        });
    }

    private function req(array $t, string $who, string $method, string $url, array $body = [])
    {
        return $this->actingAs($t[$who], 'sanctum')->json($method, $url, $body);
    }

    private function open(array $t, string $who, int $branch, float $cash = 0)
    {
        return $this->req($t, $who, 'post', '/api/shifts/open', ['branch_id' => $branch, 'opening_cash' => $cash])->assertSuccessful(); // أول واحد بيفتح، والباقي بيدخلوا على نفس وردية الفرع
    }

    private function sell(array $t, string $who, array $payments, int $qty = 1, array $extra = [])
    {
        return $this->req($t, $who, 'post', '/api/sales', [
            'items' => [['variant_id' => $t['v1'], 'quantity' => $qty]], 'payments' => $payments,
        ] + $extra);
    }

    private function customer(array $t, float $limit = 1000, string $phone = '0100'): int
    {
        return $this->req($t, 'owner', 'post', '/api/customers', ['name' => 'Ali', 'phone' => $phone, 'credit_limit' => $limit])
            ->assertCreated()->json('id');
    }

    private function supplier(array $t, string $name = 'Sup'): int
    {
        return $this->req($t, 'owner', 'post', '/api/suppliers', ['name' => $name])->assertCreated()->json('id');
    }

    private function qty(string $type, int $loc, int $variant): int
    {
        return (int) DB::table('stock_levels')->where(['location_type' => $type, 'location_id' => $loc, 'variant_id' => $variant])->value('quantity');
    }

    private function balance(array $t, string $kind, int $id): string
    {
        return $this->req($t, 'owner', 'get', "/api/$kind/$id")->assertOk()->json('balance');
    }

    private function today(): string
    {
        return Carbon::now('Africa/Cairo')->toDateString();
    }

    private function expectedCash(array $t, string $who): string
    {
        return $this->req($t, $who, 'get', '/api/shifts/current')->json('shift.expected_cash_now');
    }

    // ------------------------------------------------------------------ العملاء

    public function test_customer_crud_search_and_isolation(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');

        $id = $this->customer($t);
        $this->req($t, 'owner', 'get', "/api/customers/$id")->assertOk()->assertJsonPath('balance', '0.00')->assertJsonPath('credit_limit', '1000.00');

        $this->req($t, 'owner', 'post', '/api/customers', ['name' => 'Dup', 'phone' => '0100'])->assertStatus(422);
        $this->req($u, 'owner', 'post', '/api/customers', ['name' => 'Other', 'phone' => '0100'])->assertCreated();

        $this->req($t, 'owner', 'get', '/api/customers?search=Ali')->assertOk()->assertJsonCount(1, 'data');
        $this->req($t, 'owner', 'get', '/api/customers?search=zzz')->assertOk()->assertJsonCount(0, 'data');
        $this->req($t, 'owner', 'put', "/api/customers/$id", ['name' => 'Ali 2'])->assertOk()->assertJsonPath('name', 'Ali 2');

        $this->req($u, 'owner', 'get', "/api/customers/$id")->assertNotFound();
        $this->req($u, 'owner', 'put', "/api/customers/$id", ['name' => 'x'])->assertNotFound();

        // الكاشير يشوف بس
        $this->req($t, 'cashier', 'get', '/api/customers')->assertOk();
        $this->req($t, 'cashier', 'post', '/api/customers', ['name' => 'New'])->assertForbidden();

        // عميل بدون رصيد يتحذف
        $this->req($t, 'owner', 'delete', "/api/customers/$id")->assertOk();
        $this->req($t, 'owner', 'get', "/api/customers/$id")->assertNotFound();
    }

    public function test_credit_sale_rules_and_limit(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $id = $this->customer($t, 500);

        // بدون عميل
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 100]])->assertStatus(422);

        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 300]], 3, ['customer_id' => $id])
            ->assertCreated();
        $this->assertSame('300.00', $this->balance($t, 'customers', $id));
        $this->assertSame(17, $this->qty('branch', $t['a'], $t['v1']));

        // تجاوز الحد: 300 + 300 > 500، ولا شيء يتغير
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 300]], 3, ['customer_id' => $id])->assertStatus(422);
        $this->assertSame('300.00', $this->balance($t, 'customers', $id));
        $this->assertSame(17, $this->qty('branch', $t['a'], $t['v1']));
        $this->assertSame(1, DB::table('sales')->count());

        // جزء كاش وجزء آجل
        $this->sell($t, 'owner', [['method' => 'cash', 'amount' => 100], ['method' => 'credit', 'amount' => 100]], 2, ['customer_id' => $id])
            ->assertCreated();
        $this->assertSame('400.00', $this->balance($t, 'customers', $id));

        // عميل بحد صفر = لا ائتمان
        $zero = $this->customer($t, 0, '0111');
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 100]], 1, ['customer_id' => $zero])->assertStatus(422);

        // الأجل أكبر من المطلوب لا يفيد (مدفوع أكتر من الفاتورة بدون كاش للباقي)
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 150]], 1, ['customer_id' => $id])->assertStatus(422);
    }

    public function test_credit_sale_needs_permission_and_same_tenant_customer(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');
        $id = $this->customer($t);
        $other = $this->req($u, 'owner', 'post', '/api/customers', ['name' => 'B', 'credit_limit' => 1000])->json('id');

        $this->open($t, 'cashier', $t['a']);
        $this->sell($t, 'cashier', [['method' => 'credit', 'amount' => 100]], 1, ['customer_id' => $id])->assertForbidden();
        $this->assertSame('0.00', $this->balance($t, 'customers', $id));

        // عميل من tenant تاني مرفوض
        $this->open($t, 'owner', $t['a']);
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 100]], 1, ['customer_id' => $other])->assertStatus(422);

        // الكاشير يقدر يربط عميل ببيع عادي؟ لا يغير الرصيد
        $this->sell($t, 'cashier', [['method' => 'cash', 'amount' => 100]], 1, ['customer_id' => $id])->assertCreated();
        $this->assertSame('0.00', $this->balance($t, 'customers', $id));
    }

    public function test_collecting_debt_needs_shift_and_cannot_exceed_balance(): void
    {
        $t = $this->makeTenant();
        $id = $this->customer($t);
        $this->req($t, 'owner', 'post', "/api/customers/$id/adjust", ['amount' => 300, 'note' => 'opening balance'])->assertOk();
        $this->assertSame('300.00', $this->balance($t, 'customers', $id));

        // بدون وردية
        $this->req($t, 'manager', 'post', "/api/customers/$id/payments", ['amount' => 100, 'method' => 'cash'])->assertStatus(422);

        $this->open($t, 'manager', $t['b']);
        $this->req($t, 'manager', 'post', "/api/customers/$id/payments", ['amount' => 100, 'method' => 'cash'])
            ->assertOk()->assertJsonPath('balance', '200.00');
        $this->assertSame('100.00', $this->expectedCash($t, 'manager'));

        // كارت لا يدخل الدرج
        $this->req($t, 'manager', 'post', "/api/customers/$id/payments", ['amount' => 50, 'method' => 'card'])->assertOk();
        $this->assertSame('100.00', $this->expectedCash($t, 'manager'));
        $this->assertSame('150.00', $this->balance($t, 'customers', $id));

        // أكتر من الدين
        $this->req($t, 'manager', 'post', "/api/customers/$id/payments", ['amount' => 500, 'method' => 'cash'])->assertStatus(422);
        $this->req($t, 'manager', 'post', "/api/customers/$id/payments", ['amount' => 0, 'method' => 'cash'])->assertStatus(422);

        // الكاشير ملوش صلاحية تحصيل
        $this->open($t, 'cashier', $t['a']);
        $this->req($t, 'cashier', 'post', "/api/customers/$id/payments", ['amount' => 10, 'method' => 'cash'])->assertForbidden();

        // لا يُحذف عميل عليه دين
        $this->req($t, 'owner', 'delete', "/api/customers/$id")->assertStatus(422);

        // تسوية تحتاج سبب
        $this->req($t, 'owner', 'post', "/api/customers/$id/adjust", ['amount' => -150])->assertStatus(422);
        $this->req($t, 'owner', 'post', "/api/customers/$id/adjust", ['amount' => -150, 'note' => 'written off'])->assertOk()->assertJsonPath('balance', '0.00');

        $this->req($t, 'owner', 'get', "/api/customers/$id/ledger")->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.type', 'adjustment')->assertJsonPath('data.0.balance_after', '0.00');
    }

    public function test_void_and_refund_to_credit_adjust_the_balance(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $id = $this->customer($t);

        $sale = $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 300]], 3, ['customer_id' => $id])->assertCreated();
        $this->req($t, 'owner', 'post', '/api/sales/' . $sale->json('id') . '/void', ['reason' => 'mistake'])->assertOk();
        $this->assertSame('0.00', $this->balance($t, 'customers', $id));
        $this->assertSame(20, $this->qty('branch', $t['a'], $t['v1']));

        $sale = $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 300]], 3, ['customer_id' => $id])->assertCreated();
        $this->req($t, 'owner', 'post', '/api/sales/' . $sale->json('id') . '/refund', [
            'refund_method' => 'credit', 'items' => [['sale_item_id' => $sale->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();
        $this->assertSame('200.00', $this->balance($t, 'customers', $id));

        // فاتورة بدون عميل لا يمكن ردها على الحساب
        $cash = $this->sell($t, 'owner', [['method' => 'cash', 'amount' => 100]])->assertCreated();
        $this->req($t, 'owner', 'post', '/api/sales/' . $cash->json('id') . '/refund', [
            'refund_method' => 'credit', 'items' => [['sale_item_id' => $cash->json('items.0.id'), 'quantity' => 1]],
        ])->assertStatus(422);
        $this->assertSame(1, DB::table('sale_returns')->count());

        // رد الكاش لا يمس الحساب
        $this->assertSame('200.00', $this->balance($t, 'customers', $id));
    }

    public function test_customer_ledger_is_immutable_and_consistent(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $id = $this->customer($t);
        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 200]], 2, ['customer_id' => $id])->assertCreated();
        $this->req($t, 'owner', 'post', "/api/customers/$id/payments", ['amount' => 50, 'method' => 'cash'])->assertOk();

        $rows = $this->req($t, 'owner', 'get', "/api/customers/$id/ledger")->assertOk()->json('data');
        $this->assertSame(['payment', 'sale_credit'], array_column($rows, 'type'));
        $this->assertSame('150.00', $rows[0]['balance_after']);
        $this->assertSame('-50.00', $rows[0]['amount']);

        $row = CustomerTransaction::withoutGlobalScopes()->first();
        $this->expectException(\LogicException::class);
        $row->update(['amount' => 1]);
    }

    // ------------------------------------------------------------------ الموردين

    public function test_supplier_crud_and_isolation(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');
        $id = $this->supplier($t);

        $this->req($u, 'owner', 'get', "/api/suppliers/$id")->assertNotFound();
        $this->req($t, 'owner', 'get', '/api/suppliers?search=Sup')->assertOk()->assertJsonCount(1, 'data');
        $this->req($t, 'owner', 'put', "/api/suppliers/$id", ['phone' => '02'])->assertOk()->assertJsonPath('phone', '02');
        $this->req($t, 'cashier', 'get', '/api/suppliers')->assertForbidden();
        $this->req($t, 'manager', 'post', '/api/suppliers', ['name' => 'x'])->assertForbidden();
        $this->req($t, 'owner', 'delete', "/api/suppliers/$id")->assertOk();
    }

    public function test_receiving_from_supplier_on_credit_with_partial_payment(): void
    {
        $t = $this->makeTenant();
        $id = $this->supplier($t);
        $loc = ['type' => 'warehouse', 'id' => $t['w']];

        $items = [['variant_id' => $t['v1'], 'quantity' => 10, 'unit_cost' => 50], ['variant_id' => $t['v2'], 'quantity' => 4, 'unit_cost' => 25]];

        $this->req($t, 'owner', 'post', '/api/inventory/receive', [
            'location' => $loc, 'supplier_id' => $id, 'items' => $items, 'paid_amount' => 200, 'payment_method' => 'cash',
        ])->assertCreated()->assertJsonPath('total', '600.00')->assertJsonPath('paid_amount', '200.00')->assertJsonPath('supplier_balance', '400.00');

        $this->assertSame(10, $this->qty('warehouse', $t['w'], $t['v1']));
        $this->assertSame('400.00', $this->balance($t, 'suppliers', $id));

        $types = array_column($this->req($t, 'owner', 'get', "/api/suppliers/$id/ledger")->json('data'), 'type');
        $this->assertSame(['payment', 'purchase'], $types);

        // أخطاء: لا تتغير الأرصدة
        $bad = fn (array $extra) => $this->req($t, 'owner', 'post', '/api/inventory/receive', array_merge(['location' => $loc, 'supplier_id' => $id, 'items' => $items], $extra));
        $bad(['items' => [['variant_id' => $t['v1'], 'quantity' => 1]]])->assertStatus(422);       // بدون تكلفة
        $bad(['paid_amount' => 9999, 'payment_method' => 'cash'])->assertStatus(422);               // مدفوع أكتر من الإجمالي
        $bad(['paid_amount' => 100])->assertStatus(422);                                           // بدون طريقة دفع
        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => $loc, 'paid_amount' => 50, 'payment_method' => 'cash', 'items' => $items])->assertStatus(422); // مدفوع بدون مورد
        $this->assertSame(10, $this->qty('warehouse', $t['w'], $t['v1']));
        $this->assertSame('400.00', $this->balance($t, 'suppliers', $id));

        // بدون مورد زي الأول تماماً
        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => $loc, 'items' => [['variant_id' => $t['v1'], 'quantity' => 1]]])->assertCreated();
        $this->assertSame('400.00', $this->balance($t, 'suppliers', $id));
    }

    public function test_receive_permissions_and_cost_update(): void
    {
        $t = $this->makeTenant();
        $id = $this->supplier($t);
        $items = [['variant_id' => $t['v1'], 'quantity' => 2, 'unit_cost' => 55]];

        // مدير الفرع يستلم بس مايسجلش على مورد ولا يعدل التكلفة
        $loc = ['type' => 'branch', 'id' => $t['b']];
        $this->req($t, 'manager', 'post', '/api/inventory/receive', ['location' => $loc, 'supplier_id' => $id, 'items' => $items])->assertForbidden();
        $this->req($t, 'manager', 'post', '/api/inventory/receive', ['location' => $loc, 'update_cost' => true, 'items' => $items])->assertForbidden();
        $this->req($t, 'manager', 'post', '/api/inventory/receive', ['location' => $loc, 'items' => $items])->assertCreated();

        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => $loc, 'update_cost' => true, 'items' => $items])->assertCreated();
        $this->assertEquals(55.0, (float) DB::table('product_variants')->where('id', $t['v1'])->value('cost_price'));
        $this->assertNull(DB::table('product_variants')->where('id', $t['v2'])->value('cost_price'));
    }

    public function test_supplier_payments_returns_and_delete_guard(): void
    {
        $t = $this->makeTenant();
        $id = $this->supplier($t);
        $loc = ['type' => 'warehouse', 'id' => $t['w']];
        $this->req($t, 'owner', 'post', '/api/inventory/receive', [
            'location' => $loc, 'supplier_id' => $id, 'items' => [['variant_id' => $t['v1'], 'quantity' => 10, 'unit_cost' => 50]],
        ])->assertCreated();
        $this->assertSame('500.00', $this->balance($t, 'suppliers', $id));

        $this->req($t, 'owner', 'post', "/api/suppliers/$id/payments", ['amount' => 900, 'method' => 'cash'])->assertStatus(422);
        $this->req($t, 'owner', 'post', "/api/suppliers/$id/payments", ['amount' => 150, 'method' => 'transfer'])->assertOk()->assertJsonPath('balance', '350.00');
        $this->req($t, 'cashier', 'post', "/api/suppliers/$id/payments", ['amount' => 10, 'method' => 'cash'])->assertForbidden();
        $this->req($t, 'manager', 'post', "/api/suppliers/$id/payments", ['amount' => 10, 'method' => 'cash'])->assertForbidden();

        // مرتجع 2 قطع بتكلفة 50 = 100
        $this->req($t, 'owner', 'post', "/api/suppliers/$id/returns", [
            'location' => $loc, 'items' => [['variant_id' => $t['v1'], 'quantity' => 2, 'unit_cost' => 50]],
        ])->assertOk()->assertJsonPath('balance', '250.00');
        $this->assertSame(8, $this->qty('warehouse', $t['w'], $t['v1']));

        // مرتجع أكبر من المخزون: مفيش تغيير
        $this->req($t, 'owner', 'post', "/api/suppliers/$id/returns", [
            'location' => $loc, 'items' => [['variant_id' => $t['v1'], 'quantity' => 50, 'unit_cost' => 50]],
        ])->assertStatus(422);
        $this->assertSame(8, $this->qty('warehouse', $t['w'], $t['v1']));
        $this->assertSame('250.00', $this->balance($t, 'suppliers', $id));

        $this->req($t, 'owner', 'delete', "/api/suppliers/$id")->assertStatus(422);
    }

    // ------------------------------------------------------------------ المصروفات

    private function category(array $t, string $name = 'Rent'): int
    {
        return $this->req($t, 'owner', 'post', '/api/expense-categories', ['name' => $name])->assertCreated()->json('id');
    }

    public function test_expense_categories(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');
        $id = $this->category($t);

        $this->req($t, 'owner', 'post', '/api/expense-categories', ['name' => 'Rent'])->assertStatus(422);
        $this->req($u, 'owner', 'post', '/api/expense-categories', ['name' => 'Rent'])->assertCreated();
        $this->req($t, 'owner', 'get', '/api/expense-categories')->assertOk()->assertJsonCount(1);
        $this->req($t, 'cashier', 'get', '/api/expense-categories')->assertForbidden();

        $this->req($t, 'owner', 'post', '/api/expenses', ['category_id' => $id, 'amount' => 10, 'method' => 'card', 'branch_id' => $t['a']])->assertCreated();
        $this->req($t, 'owner', 'delete', "/api/expense-categories/$id")->assertStatus(422);
        $this->req($u, 'owner', 'post', '/api/expenses', ['category_id' => $id, 'amount' => 10, 'method' => 'card'])->assertStatus(422);
    }

    public function test_drawer_expense_reduces_expected_cash_and_needs_shift(): void
    {
        $t = $this->makeTenant();
        $cat = $this->category($t);
        $exp = fn (string $who, array $x) => $this->req($t, $who, 'post', '/api/expenses', array_merge(['category_id' => $cat, 'amount' => 30, 'method' => 'cash'], $x));

        // بدون وردية
        $exp('owner', ['branch_id' => $t['a'], 'from_drawer' => true])->assertStatus(422);

        $this->open($t, 'owner', $t['a'], 100);
        $this->sell($t, 'owner', [['method' => 'cash', 'amount' => 100]])->assertCreated();
        $this->assertSame('200.00', $this->expectedCash($t, 'owner'));

        $id = $exp('owner', ['branch_id' => $t['a'], 'from_drawer' => true, 'description' => 'tea'])->assertCreated()->json('id');
        $this->assertSame('170.00', $this->expectedCash($t, 'owner'));

        // قواعد الدرج
        $exp('owner', ['branch_id' => $t['a'], 'from_drawer' => true, 'method' => 'card'])->assertStatus(422);
        $exp('owner', ['branch_id' => $t['b'], 'from_drawer' => true])->assertStatus(422);   // فرع غير فرع الوردية
        $exp('owner', ['from_drawer' => true])->assertStatus(422);                              // بدون فرع

        // مصروف عادي (مش من الدرج) ما بيمسش الدرج
        $exp('owner', ['branch_id' => $t['a']])->assertCreated();
        $this->assertSame('170.00', $this->expectedCash($t, 'owner'));

        // حذف مصروف الدرج والوردية مفتوحة يرجع الفلوس
        $this->req($t, 'owner', 'delete', "/api/expenses/$id")->assertOk();
        $this->assertSame('200.00', $this->expectedCash($t, 'owner'));

        // بعد القفل لا يحذف
        $id2 = $exp('owner', ['branch_id' => $t['a'], 'from_drawer' => true])->assertCreated()->json('id');
        $shiftId = $this->req($t, 'owner', 'get', '/api/shifts/current')->json('shift.id');
        $this->req($t, 'owner', 'post', "/api/shifts/$shiftId/close", ['closing_cash' => 170])->assertOk()->assertJsonPath('expected_cash', '170.00')->assertJsonPath('difference', '0.00');
        $this->req($t, 'owner', 'delete', "/api/expenses/$id2")->assertStatus(422);
    }

    public function test_expense_branch_access_and_listing(): void
    {
        $t = $this->makeTenant();
        $cat = $this->category($t);
        $exp = fn (string $who, array $x) => $this->req($t, $who, 'post', '/api/expenses', array_merge(['category_id' => $cat, 'amount' => 40, 'method' => 'transfer'], $x));

        $exp('manager', ['branch_id' => $t['b']])->assertCreated();          // فرعه
        $exp('manager', ['branch_id' => $t['a']])->assertForbidden();        // فرع غيره
        $exp('manager', [])->assertForbidden();                              // مصروف عام
        $exp('cashier', ['branch_id' => $t['a']])->assertForbidden();        // بلا صلاحية
        $exp('owner', [])->assertCreated();                                  // عام للمالك
        $exp('owner', ['branch_id' => $t['a'], 'amount' => 10])->assertCreated();

        $res = $this->req($t, 'owner', 'get', '/api/expenses')->assertOk();
        $res->assertJsonCount(3, 'data')->assertJsonPath('meta.amount_total', '90.00');
        $this->req($t, 'owner', 'get', '/api/expenses?branch_id=' . $t['a'])->assertOk()->assertJsonPath('meta.amount_total', '10.00');

        // المدير يشوف فرعه بس
        $this->req($t, 'manager', 'get', '/api/expenses')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.amount_total', '40.00');

        // التعديل: التصنيف والوصف فقط، والمبلغ لا يتغير
        $id = $res->json('data.0.id');
        $this->req($t, 'owner', 'put', "/api/expenses/$id", ['description' => 'edited', 'amount' => 999])->assertOk()->assertJsonPath('description', 'edited');
        $this->assertSame(90.0, (float) DB::table('expenses')->sum('amount'));
        $this->req($t, 'manager', 'put', "/api/expenses/$id", ['description' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------------ التقارير

    public function test_profit_and_loss_and_expense_report(): void
    {
        $t = $this->makeTenant();
        $rent = $this->category($t, 'Rent');
        $misc = $this->category($t, 'Misc');
        $this->open($t, 'owner', $t['a']);
        $this->sell($t, 'owner', [['method' => 'cash', 'amount' => 300]], 3)->assertCreated();   // مبيعات 300 / تكلفة 120

        $this->req($t, 'owner', 'post', '/api/expenses', ['category_id' => $rent, 'amount' => 50, 'method' => 'card', 'branch_id' => $t['a']])->assertCreated();
        $this->req($t, 'owner', 'post', '/api/expenses', ['category_id' => $misc, 'amount' => 20, 'method' => 'cash'])->assertCreated();   // عام

        $d = $this->today();
        $this->req($t, 'owner', 'get', "/api/reports/profit-loss?from=$d&to=$d")->assertOk()
            ->assertJsonPath('net_sales', '300.00')->assertJsonPath('cogs', '120.00')->assertJsonPath('gross_profit', '180.00')
            ->assertJsonPath('expenses', '70.00')->assertJsonPath('net_profit', '110.00')
            ->assertJsonPath('expenses_by_category.0.name', 'Rent')->assertJsonPath('expenses_by_category.0.total', '50.00');

        // فرع محدد: مصروفات الفرع بس
        $this->req($t, 'owner', 'get', "/api/reports/profit-loss?from=$d&to=$d&branch_id=" . $t['a'])->assertOk()
            ->assertJsonPath('expenses', '50.00')->assertJsonPath('net_profit', '130.00');
        $this->req($t, 'owner', 'get', "/api/reports/profit-loss?from=$d&to=$d&branch_id=" . $t['b'])->assertOk()
            ->assertJsonPath('net_sales', '0.00')->assertJsonPath('expenses', '0.00');

        $this->req($t, 'owner', 'get', "/api/reports/expenses?from=$d&to=$d")->assertOk()
            ->assertJsonPath('total', '70.00')->assertJsonCount(2, 'by_category')->assertJsonCount(2, 'by_branch')->assertJsonCount(2, 'by_method');

        // فترة تانية فاضية
        $this->req($t, 'owner', 'get', '/api/reports/profit-loss?from=2020-01-01&to=2020-01-02')->assertOk()->assertJsonPath('net_profit', '0.00');

        // المدير (reports.view بدون financial) مرفوض
        $this->req($t, 'manager', 'get', "/api/reports/profit-loss?from=$d&to=$d")->assertForbidden();
        $this->req($t, 'manager', 'get', "/api/reports/debts")->assertForbidden();
        // لكن تقرير المصروفات لفرعه مسموح، والعام مش بيظهر له
        $this->req($t, 'manager', 'get', "/api/reports/expenses?from=$d&to=$d")->assertOk()->assertJsonPath('total', '0.00');
    }

    public function test_debts_report_and_credit_in_payment_methods_report(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $cid = $this->customer($t);
        $sid = $this->supplier($t);

        $this->sell($t, 'owner', [['method' => 'credit', 'amount' => 300]], 3, ['customer_id' => $cid])->assertCreated();
        $this->req($t, 'owner', 'post', '/api/inventory/receive', [
            'location' => ['type' => 'warehouse', 'id' => $t['w']], 'supplier_id' => $sid,
            'items' => [['variant_id' => $t['v1'], 'quantity' => 5, 'unit_cost' => 50]],
        ])->assertCreated();

        $this->req($t, 'owner', 'get', '/api/reports/debts')->assertOk()
            ->assertJsonPath('receivable_total', '300.00')->assertJsonPath('payable_total', '250.00')->assertJsonPath('net_position', '50.00')
            ->assertJsonPath('customers.0.name', 'Ali')->assertJsonPath('suppliers.0.balance', '250.00');

        $d = $this->today();
        $this->req($t, 'owner', 'get', "/api/reports/sales?from=$d&to=$d&group_by=method")->assertOk()
            ->assertJsonPath('totals.received', '0.00')->assertJsonPath('credit.sold_on_credit', '300.00')->assertJsonPath('credit.net', '300.00');
    }

    public function test_new_permissions_exist_and_are_assigned_to_default_roles(): void
    {
        foreach (['customers.collect', 'customers.credit', 'suppliers.pay'] as $p) {
            $this->assertContains($p, Permissions::all());
        }
        $t = $this->makeTenant();
        app(CurrentTenant::class)->runAs($t['tenant'], function () use ($t) {
            $this->assertTrue($t['manager']->can('customers.credit'));
            $this->assertTrue($t['manager']->can('customers.collect'));
            $this->assertFalse($t['cashier']->can('customers.credit'));
            $this->assertFalse($t['cashier']->can('suppliers.pay'));
        });
    }
}

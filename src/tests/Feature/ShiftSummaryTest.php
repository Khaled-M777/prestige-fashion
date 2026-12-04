<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

use Illuminate\Support\Facades\DB;
class ShiftSummaryTest extends TestCase
{
    use RefreshDatabase;

    /** عميل: فرعين A,B؛ أونر، مدير (A)، كاشير (A)؛ منتج بسعر 100 بمتغيرين؛ رصيد 10 من كل متغير في الفرع A */
    private function makeTenant(string $slug): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'currency' => 'EGP']);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $mk = fn ($name, $role = null, $owner = false) => tap(
                User::forceCreate(['name' => $name, 'email' => "$name@$slug.test", 'password' => 'password123', 'is_owner' => $owner]),
                fn ($u) => $role ? $u->assignRole($role) : null
            );

            $owner = $mk('owner', null, true);
            $manager = $mk('manager', 'مدير فرع');
            $cashier = $mk('cashier', 'كاشير');

            Warehouse::create(['name' => 'WH', 'code' => 'W1', 'is_main' => true]);
            $a = Branch::create(['name' => 'Branch A', 'code' => 'A']);
            $b = Branch::create(['name' => 'Branch B', 'code' => 'B']);
            $manager->branches()->attach($a->id);
            $cashier->branches()->attach($a->id);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $c2 = Color::create(['name' => 'White', 'code' => 'WHT']);
            $cat = Category::create(['name' => 'Tees']);

            $ownerFresh = $owner->fresh();
            $res = $this->actingAs($ownerFresh, 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100, 'cost_price' => 40,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id, $c2->id],
            ])->assertCreated();
            $v1 = $res->json('variants.0.id');
            $v2 = $res->json('variants.1.id');

            $this->actingAs($ownerFresh, 'sanctum')->postJson('/api/inventory/receive', [
                'location' => ['type' => 'branch', 'id' => $a->id],
                'items' => [['variant_id' => $v1, 'quantity' => 10], ['variant_id' => $v2, 'quantity' => 10]],
            ])->assertCreated();

            return [
                'tenant' => $tenant, 'owner' => $ownerFresh,
                'manager' => $manager->fresh(), 'cashier' => $cashier->fresh(),
                'a' => $a->id, 'b' => $b->id, 'v1' => $v1, 'v2' => $v2,
            ];
        });
    }

    private function openShift(array $t, string $who = 'cashier', ?int $branch = null, float $cash = 100)
    {
        return $this->actingAs($t[$who], 'sanctum')->postJson('/api/shifts/open', [
            'branch_id' => $branch ?? $t['a'], 'opening_cash' => $cash,
        ]);
    }

    private function sell(array $t, string $who, array $items, ?array $payments = null, array $extra = [])
    {
        return $this->actingAs($t[$who], 'sanctum')->postJson('/api/sales', array_merge([
            'items' => $items,
            'payments' => $payments ?? [['method' => 'cash', 'amount' => 1000]],
        ], $extra));
    }

    public function test_summary_covers_sales_discounts_voids_expenses_drawer_and_profit(): void
    {
        $t = $this->makeTenant('alpha');
        $shiftId = $this->openShift($t, 'manager', null, 100)->assertCreated()->json('id');

        // فاتورة 1: قطعتين بخصم 20 => 180، كاش 200، باقي 20
        $s1 = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 2, 'discount' => 20]], [['method' => 'cash', 'amount' => 200]])->assertCreated();
        // فاتورة 2: 100 كارت
        $this->sell($t, 'manager', [['variant_id' => $t['v2'], 'quantity' => 1]], [['method' => 'card', 'amount' => 100]])->assertCreated();
        // فاتورة 3: تتلغي
        $s3 = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]])->assertCreated();
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $s3->json('id') . '/void', ['reason' => 'خطأ'])->assertOk();

        // مصروف 30 من درج الوردية
        app(CurrentTenant::class)->runAs($t['tenant'], function () use ($t, $shiftId) {
            $cat = DB::table('expense_categories')->insertGetId(['tenant_id' => $t['tenant']->id, 'name' => 'نظافة', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('expenses')->insert([
                'tenant_id' => $t['tenant']->id, 'category_id' => $cat, 'branch_id' => $t['a'], 'amount' => '30.00', 'method' => 'cash',
                'shift_id' => $shiftId, 'spent_on' => now()->toDateString(), 'description' => 'منظفات', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $r = $this->actingAs($t['owner'], 'sanctum')->getJson("/api/shifts/$shiftId/summary")->assertOk();
        $r->assertJsonPath('sales.invoices', 2)
            ->assertJsonPath('sales.items_qty', 3)
            ->assertJsonPath('sales.gross', '300.00')
            ->assertJsonPath('sales.discounts', '20.00')
            ->assertJsonPath('sales.total', '280.00')
            ->assertJsonPath('discounts.invoices', 1)
            ->assertJsonPath('voided.count', 1)
            ->assertJsonPath('payments.cash.amount', '200.00')
            ->assertJsonPath('payments.card.amount', '100.00')
            ->assertJsonPath('expenses.total', '30.00')
            ->assertJsonPath('expenses.by_category.0.name', 'نظافة')
            ->assertJsonPath('drawer.change_given', '20.00')
            ->assertJsonPath('drawer.expected', '250.00')
            ->assertJsonPath('net.net_sales', '280.00')
            ->assertJsonPath('net.net_after_expenses', '250.00')
            ->assertJsonPath('profit.cogs', '120.00')
            ->assertJsonPath('profit.gross_profit', '160.00')
            ->assertJsonPath('profit.net_profit', '130.00')
            ->assertJsonPath('top_products.0.qty', 3)
            ->assertJsonCount(2, 'items_sold');
        $items = collect($r->json('items_sold'))->sortByDesc('qty')->values();
        $this->assertSame([2, '180.00'], [$items[0]['qty'], $items[0]['total']]);
        $this->assertSame([1, '100.00'], [$items[1]['qty'], $items[1]['total']]);
        $this->assertCount(3, $r->json('invoices'));

        // نفس رقم الدرج المتوقع اللي بيستخدمه إغلاق الوردية
        $cur = $this->actingAs($t['manager'], 'sanctum')->getJson('/api/shifts/current')->assertOk();
        $this->assertSame($cur->json('shift.expected_cash_now'), $r->json('drawer.expected'));

        // المالك بيدخل على نفس وردية الفرع، والمرتجع (90 كاش) بيتسجّل عليها وبيقلّل الدرج
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertOk()->assertJsonPath('id', $shiftId);
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $s1->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $s1->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();
        $o = $this->actingAs($t['owner'], 'sanctum')->getJson("/api/shifts/$shiftId/summary")->assertOk();
        $o->assertJsonPath('returns.count', 1)->assertJsonPath('returns.total', '90.00')->assertJsonPath('drawer.cash_refunds', '90.00');
        $this->assertEqualsWithDelta((float) $r->json('drawer.expected') - 90, (float) $o->json('drawer.expected'), 0.001);
    }

    public function test_summary_access_rules_and_profit_visibility(): void
    {
        $t = $this->makeTenant('alpha');
        $shiftId = $this->openShift($t, 'manager', null, 0)->assertCreated()->json('id');

        // الكاشير مايشوفش وردية فرع مش بتاعه
        $other = $this->openShift($t, 'owner', $t['b'], 0)->assertCreated()->json('id');
        $this->actingAs($t['cashier'], 'sanctum')->getJson("/api/shifts/$other/summary")->assertForbidden();
        // وردية فرعه المشتركة يشوفها، والربح مخفي عنه لو معندوش reports.financial
        $mine = $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertOk()->json('id');
        $this->assertSame($shiftId, $mine);
        $own = $this->actingAs($t['cashier'], 'sanctum')->getJson("/api/shifts/$mine/summary")->assertOk();
        $this->assertNull($own->json('profit'));
        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/shifts/999999/summary')->assertNotFound();
    }
}

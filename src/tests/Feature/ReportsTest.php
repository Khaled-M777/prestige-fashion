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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    /** سعر 100، تكلفة 40. رصيد: فرع A: v1=20,v2=2 — فرع B: v1=20 */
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

            Warehouse::create(['name' => 'WH', 'code' => 'W1', 'is_main' => true]);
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
                'a' => $a->id, 'b' => $b->id, 'v1' => $v1, 'v2' => $v2,
            ];
        });
    }

    private function open(array $t, string $who, int $branch, float $cash = 0)
    {
        return $this->actingAs($t[$who], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $branch, 'opening_cash' => $cash]);
    }

    private function sell(array $t, string $who, array $items, array $payments, array $extra = [])
    {
        return $this->actingAs($t[$who], 'sanctum')->postJson('/api/sales', ['items' => $items, 'payments' => $payments] + $extra)->assertCreated();
    }

    private function api(array $t, string $who, string $url)
    {
        return $this->actingAs($t[$who], 'sanctum')->getJson($url);
    }

    private function today(): string
    {
        return Carbon::now('Africa/Cairo')->toDateString();
    }

    public function test_daily_totals_with_returns_discount_voids_and_profit(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();

        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $s2 = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 3, 'discount' => 30]], [['method' => 'cash', 'amount' => 300]]);
        $voided = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $voided->json('id') . '/void', ['reason' => 'x'])->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $s2->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $s2->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();

        $res = $this->api($t, 'owner', '/api/reports/sales?from=' . $this->today() . '&to=' . $this->today())->assertOk();

        $res->assertJsonCount(1, 'rows')
            ->assertJsonPath('totals.invoices', 2)
            ->assertJsonPath('totals.subtotal', '400.00')
            ->assertJsonPath('totals.discount', '30.00')
            ->assertJsonPath('totals.sales', '370.00')
            ->assertJsonPath('totals.returns', '90.00')
            ->assertJsonPath('totals.net', '280.00')
            ->assertJsonPath('totals.cogs', '120.00')    // 4 قطع × 40 − مرتجع 1 × 40
            ->assertJsonPath('totals.profit', '160.00')
            ->assertJsonPath('rows.0.key', $this->today());
    }

    public function test_days_without_sales_are_filled_with_zero(): void
    {
        $t = $this->makeTenant();
        $from = Carbon::now('Africa/Cairo')->subDays(2)->toDateString();

        $res = $this->api($t, 'owner', "/api/reports/sales?from=$from&to=" . $this->today())->assertOk();

        $res->assertJsonCount(3, 'rows')->assertJsonPath('rows.0.sales', '0.00')->assertJsonPath('totals.invoices', 0);
    }

    public function test_dates_use_the_tenant_timezone_not_utc(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $late = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $early = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);

        // 00:30 بتوقيت القاهرة = لسه اليوم اللي قبله بتوقيت UTC
        DB::table('sales')->where('id', $late->json('id'))
            ->update(['created_at' => Carbon::parse('2026-10-08 00:30', 'Africa/Cairo')->utc()->toDateTimeString()]);
        DB::table('sales')->where('id', $early->json('id'))
            ->update(['created_at' => Carbon::parse('2026-10-07 23:30', 'Africa/Cairo')->utc()->toDateTimeString()]);

        $this->api($t, 'owner', '/api/reports/sales?from=2026-10-08&to=2026-10-08')->assertJsonPath('totals.invoices', 1);
        $this->api($t, 'owner', '/api/reports/sales?from=2026-10-07&to=2026-10-07')->assertJsonPath('totals.invoices', 1);
        $this->api($t, 'owner', '/api/reports/sales?from=2026-10-07&to=2026-10-08')->assertJsonPath('totals.invoices', 2)->assertJsonCount(2, 'rows');
    }

    public function test_group_by_branch_and_cashier_and_branch_scoping(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $this->open($t, 'manager', $t['b'])->assertCreated();
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 2]], [['method' => 'cash', 'amount' => 200]]);

        $byBranch = $this->api($t, 'owner', '/api/reports/sales?group_by=branch')->assertOk();
        $byBranch->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.label', 'Branch B')->assertJsonPath('rows.0.sales', '200.00')
            ->assertJsonPath('rows.1.label', 'Branch A');

        $this->api($t, 'owner', '/api/reports/sales?group_by=cashier')->assertOk()
            ->assertJsonPath('rows.0.label', 'Manager')->assertJsonPath('rows.1.label', 'Owner');

        // المدير مربوط بالفرع B بس
        $mine = $this->api($t, 'manager', '/api/reports/sales')->assertOk();
        $mine->assertJsonPath('totals.sales', '200.00');
        $this->api($t, 'manager', '/api/reports/sales?branch_id=' . $t['a'])->assertForbidden();
    }

    public function test_cost_and_profit_are_hidden_without_financial_permission(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'manager', $t['b'])->assertCreated();
        $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 2]], [['method' => 'cash', 'amount' => 200]]);

        $m = $this->api($t, 'manager', '/api/reports/sales')->assertOk();
        $this->assertArrayNotHasKey('profit', $m->json('totals'));
        $this->assertArrayNotHasKey('cogs', $m->json('rows.0'));

        $p = $this->api($t, 'manager', '/api/reports/products')->assertOk();
        $this->assertArrayNotHasKey('profit', $p->json('data.0'));
        $this->api($t, 'manager', '/api/reports/products?sort=profit')->assertForbidden();

        $this->api($t, 'manager', '/api/reports/stock')->assertOk()->assertJsonMissingPath('stock_value');

        $o = $this->api($t, 'owner', '/api/reports/sales?branch_id=' . $t['b'])->assertOk();
        $o->assertJsonPath('totals.profit', '120.00');
    }

    public function test_top_products_net_of_returns_and_ordering(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $s = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 3], ['variant_id' => $t['v2'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 400]]);

        $line = collect($s->json('items'))->firstWhere('variant.id', $t['v1']);
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $s->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $line['id'], 'quantity' => 1]],
        ])->assertCreated();

        $top = $this->api($t, 'owner', '/api/reports/products')->assertOk();
        $top->assertJsonPath('data.0.variant.id', $t['v1'])->assertJsonPath('data.0.sold', 3)
            ->assertJsonPath('data.0.returned', 1)->assertJsonPath('data.0.net_qty', 2)
            ->assertJsonPath('data.0.revenue', '200.00')->assertJsonPath('data.0.profit', '120.00')
            ->assertJsonPath('data.1.variant.id', $t['v2']);

        $this->api($t, 'owner', '/api/reports/products?order=asc&limit=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.variant.id', $t['v2']);
        $this->api($t, 'owner', '/api/reports/products?sort=revenue')->assertOk()->assertJsonPath('data.0.variant.id', $t['v1']);
    }

    public function test_stock_report_low_slow_and_value(): void
    {
        $t = $this->makeTenant();

        $r = $this->api($t, 'owner', '/api/reports/stock?low_threshold=3')->assertOk();
        $r->assertJsonPath('total_units', 42)->assertJsonPath('stock_value', '1680.00');
        $this->assertCount(1, $r->json('low'));
        $this->assertSame($t['v2'], $r->json('low.0.variant.id'));
        $this->assertCount(2, $r->json('slow')); // لسه مفيش مبيعات

        $this->open($t, 'owner', $t['a'])->assertCreated();
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);

        $r = $this->api($t, 'owner', '/api/reports/stock?low_threshold=3')->assertOk();
        $this->assertCount(1, $r->json('slow'));
        $this->assertSame($t['v2'], $r->json('slow.0.variant.id'));

        // المدير بيشوف مخزون فرعه بس
        $m = $this->api($t, 'manager', '/api/reports/stock')->assertOk();
        $m->assertJsonPath('total_units', 20);
    }

    public function test_payment_method_breakdown_nets_change_and_refunds(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $s1 = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 150]]);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'card', 'amount' => 100]]);
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $s1->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $s1->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();

        $res = $this->api($t, 'owner', '/api/reports/sales?group_by=method')->assertOk();
        $rows = collect($res->json('rows'))->keyBy('key');

        $this->assertSame('100.00', $rows['cash']['received']);   // 150 − باقي 50
        $this->assertSame('100.00', $rows['cash']['refunded']);
        $this->assertSame('0.00', $rows['cash']['net']);
        $this->assertSame('100.00', $rows['card']['received']);
        $res->assertJsonPath('totals.received', '200.00')->assertJsonPath('totals.net', '100.00');
    }

    public function test_overview_numbers(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 2]], [['method' => 'cash', 'amount' => 200]]);

        $res = $this->api($t, 'owner', '/api/reports/overview')->assertOk();
        $res->assertJsonPath('date', $this->today())
            ->assertJsonPath('today.invoices', 2)->assertJsonPath('today.sales', '300.00')
            ->assertJsonPath('today.avg_invoice', '150.00')
            ->assertJsonPath('open_shifts', 1)->assertJsonPath('low_stock_count', 1)
            ->assertJsonCount(7, 'last_7_days');
    }

    public function test_overview_date_range(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a'])->assertCreated();
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 2]], [['method' => 'cash', 'amount' => 200]]);
        $today = $this->today();
        $from = \Illuminate\Support\Carbon::parse($today)->subDays(29)->toDateString();

        $res = $this->api($t, 'owner', "/api/reports/overview?from=$from&to=$today")->assertOk();
        $res->assertJsonPath('range.from', $from)->assertJsonPath('range.to', $today)
            ->assertJsonCount(30, 'range.rows')
            ->assertJsonPath('range.totals.invoices', 2)->assertJsonPath('range.totals.sales', '300.00')
            ->assertJsonPath('range.totals.avg_invoice', '150.00')
            ->assertJsonPath('open_shifts', 1);
        $this->assertNull($res->json('last_7_days'));

        // فترة قبل البيع: صفر
        $old = \Illuminate\Support\Carbon::parse($today)->subDays(40)->toDateString();
        $this->api($t, 'owner', "/api/reports/overview?from=$old&to=$old")->assertOk()
            ->assertJsonPath('range.totals.invoices', 0)->assertJsonCount(1, 'range.rows');

        $this->api($t, 'owner', "/api/reports/overview?from=$today&to=$old")->assertStatus(422);
        $this->api($t, 'owner', '/api/reports/overview?from=2026/10/01')->assertStatus(422);
    }

    public function test_shift_differences_report(): void
    {
        $t = $this->makeTenant();
        $id = $this->open($t, 'owner', $t['a'], 100)->json('id');
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);
        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/shifts/$id/close", ['closing_cash' => 190])->assertOk();

        $res = $this->api($t, 'owner', '/api/reports/shifts')->assertOk();
        $res->assertJsonPath('totals.shifts', 1)->assertJsonPath('totals.shortage', '-10.00')
            ->assertJsonPath('totals.overage', '0.00')->assertJsonPath('rows.0.branch', 'Branch A')
            ->assertJsonPath('rows.0.expected_cash', '200.00');
    }

    public function test_permissions_validation_and_tenant_isolation(): void
    {
        $alpha = $this->makeTenant('alpha');
        $beta = $this->makeTenant('beta');

        $this->api($alpha, 'cashier', '/api/reports/overview')->assertForbidden();

        $this->api($alpha, 'owner', '/api/reports/sales?from=2026-10-10&to=2026-10-01')->assertStatus(422);
        $this->api($alpha, 'owner', '/api/reports/sales?from=2024-01-01&to=2026-01-01')->assertStatus(422);
        $this->api($alpha, 'owner', '/api/reports/sales?group_by=nonsense')->assertStatus(422);
        $this->api($alpha, 'owner', '/api/reports/sales?from=10/10/2026')->assertStatus(422);

        $this->open($alpha, 'owner', $alpha['a'])->assertCreated();
        $this->sell($alpha, 'owner', [['variant_id' => $alpha['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 100]]);

        $this->api($beta, 'owner', '/api/reports/sales')->assertOk()->assertJsonPath('totals.invoices', 0);
        $this->api($beta, 'owner', '/api/reports/sales?branch_id=' . $alpha['a'])->assertForbidden();
        $this->api($beta, 'owner', '/api/reports/products')->assertOk()->assertJsonCount(0, 'data');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Sale;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use App\Support\StockLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesTest extends TestCase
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

    private function qty(array $t, int $variant, ?int $branch = null): int
    {
        return app(CurrentTenant::class)->runAs($t['tenant'], fn () => app(StockService::class)
            ->quantity(StockLocation::make('branch', $branch ?? $t['a']), $variant));
    }

    public function test_sale_requires_an_open_shift(): void
    {
        $t = $this->makeTenant('alpha');

        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]])->assertStatus(422);
        $this->assertSame(10, $this->qty($t, $t['v1']));
    }

    public function test_sale_computes_totals_deducts_stock_and_gives_change(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();

        $res = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 2], ['variant_id' => $t['v2'], 'quantity' => 1]],
            [['method' => 'cash', 'amount' => 400]])->assertCreated();

        $res->assertJsonPath('number', 'S-000001')->assertJsonPath('total', '300.00')
            ->assertJsonPath('paid_total', '400.00')->assertJsonPath('change_due', '100.00')->assertJsonPath('status', 'completed');
        $this->assertSame(8, $this->qty($t, $t['v1']));
        $this->assertSame(9, $this->qty($t, $t['v2']));

        // التكلفة مش بتظهر في الفاتورة
        $this->assertStringNotContainsString('unit_cost', $res->getContent());
    }

    public function test_sale_can_return_the_receipt_html_for_instant_printing(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();

        $plain = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]])->assertCreated();
        $this->assertNull($plain->json('receipt_html'));

        $res = $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/sales?receipt=1', [
            'items' => [['variant_id' => $t['v1'], 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ])->assertCreated();
        $html = $res->json('receipt_html');
        $this->assertStringContainsString('<!doctype html>', $html);
        $this->assertStringContainsString($res->json('number'), $html);
        $this->assertStringContainsString('@page', $html);
    }

    public function test_only_one_open_shift_per_user_and_branch_access_is_enforced(): void
    {
        $t = $this->makeTenant('alpha');

        // وردية واحدة لكل فرع: أي حد يفتح والوردية مفتوحة بيدخل عليها
        $id = $this->openShift($t)->assertCreated()->json('id');
        $this->openShift($t)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('joined', true);
        $this->openShift($t, 'manager', $t['a'])->assertOk()->assertJsonPath('id', $id);
        $this->actingAs($t['manager'], 'sanctum')->getJson('/api/shifts/current')->assertJsonPath('shift.id', $id);
        // فرع تاني = وردية تانية
        $this->assertNotSame($id, $this->openShift($t, 'owner', $t['b'])->assertCreated()->json('id'));

        // الكاشير مش مربوط بالفرع B
        $t2 = $this->makeTenant('beta');
        $this->openShift($t2, 'cashier', $t2['b'])->assertForbidden();
    }

    public function test_insufficient_stock_blocks_sale_unless_tenant_allows_negative(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();

        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 11]], [['method' => 'cash', 'amount' => 1100]])
            ->assertStatus(422)->assertJsonPath('available', 10);
        $this->assertSame(10, $this->qty($t, $t['v1']));
        $this->assertSame(0, Sale::withoutGlobalScopes()->count());

        $t['tenant']->update(['settings' => ['allow_negative_stock' => true]]);
        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 11]], [['method' => 'cash', 'amount' => 1100]])->assertCreated();
        $this->assertSame(-1, $this->qty($t, $t['v1']));
    }

    public function test_payment_validation(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $item = [['variant_id' => $t['v1'], 'quantity' => 1]];

        $this->sell($t, 'cashier', $item, [['method' => 'cash', 'amount' => 50]])->assertStatus(422);
        // باقي من كارت مش مسموح
        $this->sell($t, 'cashier', $item, [['method' => 'card', 'amount' => 150]])->assertStatus(422);
        // دفع مختلط
        $this->sell($t, 'cashier', $item, [['method' => 'card', 'amount' => 60], ['method' => 'cash', 'amount' => 40]])->assertCreated();
        $this->assertSame(9, $this->qty($t, $t['v1']));
    }

    public function test_discount_and_price_override_need_permissions(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $this->openShift($t, 'manager')->assertOk();

        $discounted = [['variant_id' => $t['v1'], 'quantity' => 2, 'discount' => 20]];
        $repriced = [['variant_id' => $t['v1'], 'quantity' => 1, 'unit_price' => 80]];

        $this->sell($t, 'cashier', $discounted)->assertForbidden();
        $this->sell($t, 'cashier', $repriced)->assertForbidden();
        $this->assertSame(10, $this->qty($t, $t['v1']));

        $this->sell($t, 'manager', $discounted)->assertCreated()->assertJsonPath('total', '180.00')->assertJsonPath('discount_total', '20.00');
        $this->sell($t, 'manager', $repriced)->assertCreated()->assertJsonPath('total', '80.00');
    }

    public function test_client_uuid_makes_sale_creation_idempotent(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $items = [['variant_id' => $t['v1'], 'quantity' => 1]];

        $first = $this->sell($t, 'cashier', $items, null, ['client_uuid' => 'abc-123'])->assertCreated();
        $second = $this->sell($t, 'cashier', $items, null, ['client_uuid' => 'abc-123'])->assertOk();

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(9, $this->qty($t, $t['v1']));
    }

    public function test_void_restores_stock_and_has_guards(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $id = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 3]])->json('id');

        // الكاشير معندوش صلاحية الإلغاء
        $this->actingAs($t['cashier'], 'sanctum')->postJson("/api/sales/$id/void", ['reason' => 'x'])->assertForbidden();

        // المدير بيلغي بشرط الوردية مفتوحة
        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/void", [])->assertStatus(422); // السبب مطلوب
        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/void", ['reason' => 'mistake'])
            ->assertOk()->assertJsonPath('status', 'voided');
        $this->assertSame(10, $this->qty($t, $t['v1']));

        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/void", ['reason' => 'again'])->assertStatus(422);
    }

    public function test_void_is_blocked_after_shift_close_or_with_returns(): void
    {
        $t = $this->makeTenant('alpha');
        $shiftId = $this->openShift($t)->json('id');
        $one = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 2]]);
        $two = $this->sell($t, 'cashier', [['variant_id' => $t['v2'], 'quantity' => 1]]);

        // مرتجع على الفاتورة الأولى => مينفعش تتلغي
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/sales/' . $one->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $one->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $one->json('id') . '/void', ['reason' => 'x'])->assertStatus(422);

        // قفل وردية الكاشير => فاتورتها مينفعش تتلغي
        $this->actingAs($t['cashier'], 'sanctum')->postJson("/api/shifts/$shiftId/close", ['closing_cash' => 100])->assertOk();
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $two->json('id') . '/void', ['reason' => 'x'])->assertStatus(422);
    }

    public function test_partial_refunds_restock_and_split_discount_exactly(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t, 'manager')->assertCreated();
        $sale = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 3, 'discount' => 30]])->assertCreated();
        $this->assertSame('270.00', $sale->json('total'));
        $line = $sale->json('items.0.id');
        $id = $sale->json('id');

        $r1 = $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/refund", [
            'refund_method' => 'cash', 'reason' => 'size', 'items' => [['sale_item_id' => $line, 'quantity' => 1]],
        ])->assertCreated();
        $this->assertSame('90.00', $r1->json('refund_total'));
        $this->assertSame('R-000001', $r1->json('number'));
        $this->assertSame(8, $this->qty($t, $t['v1']));

        // أكتر من المتاح
        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/refund", [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $line, 'quantity' => 3]],
        ])->assertStatus(422);

        // الباقي (قطعتين) => 180 بالظبط
        $r2 = $this->actingAs($t['manager'], 'sanctum')->postJson("/api/sales/$id/refund", [
            'refund_method' => 'card', 'items' => [['sale_item_id' => $line, 'quantity' => 2]],
        ])->assertCreated();
        $this->assertSame('180.00', $r2->json('refund_total'));
        $this->assertSame(10, $this->qty($t, $t['v1']));

        $this->actingAs($t['manager'], 'sanctum')->getJson("/api/sales/$id")
            ->assertOk()->assertJsonPath('items.0.returned_quantity', 3)->assertJsonCount(2, 'returns');
    }

    public function test_refund_needs_open_shift_and_permission(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $sale = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]]);
        $payload = ['refund_method' => 'cash', 'items' => [['sale_item_id' => $sale->json('items.0.id'), 'quantity' => 1]]];

        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/sales/' . $sale->json('id') . '/refund', $payload)->assertForbidden();
        // بعد قفل وردية الفرع مفيش مرتجع لحد ما وردية تتفتح
        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/shifts/' . $sale->json('shift_id') . '/close', ['closing_cash' => 0])->assertOk();
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $sale->json('id') . '/refund', $payload)->assertStatus(422);
    }

    public function test_closing_shift_computes_expected_cash_and_difference(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t, 'manager', $t['a'], 100)->assertCreated();

        // بيع 100 ودفع 150 كاش (باقي 50) + بيع 100 كارت
        $s1 = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 1]], [['method' => 'cash', 'amount' => 150]])->assertCreated();
        $this->sell($t, 'manager', [['variant_id' => $t['v2'], 'quantity' => 1]], [['method' => 'card', 'amount' => 100]])->assertCreated();
        // مرتجع كاش 100
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $s1->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $s1->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();

        $shift = $this->actingAs($t['manager'], 'sanctum')->getJson('/api/shifts/current')->json('shift');
        $this->assertSame('100.00', $shift['expected_cash_now']); // 100 + 150 - 50 - 100

        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/shifts/' . $shift['id'] . '/close', ['closing_cash' => 90])
            ->assertOk()->assertJsonPath('expected_cash', '100.00')->assertJsonPath('difference', '-10.00')->assertJsonPath('status', 'closed');

        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/shifts/' . $shift['id'] . '/close', ['closing_cash' => 90])->assertStatus(422);
        $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 1]])->assertStatus(422); // مفيش وردية
    }

    public function test_branch_shift_is_closed_by_anyone_in_the_branch_only(): void
    {
        $t = $this->makeTenant('alpha');
        $other = $this->openShift($t, 'owner', $t['b'])->assertCreated()->json('id');
        $id = $this->openShift($t, 'manager')->json('id');

        // الكاشير مش في الفرع B
        $this->actingAs($t['cashier'], 'sanctum')->postJson("/api/shifts/$other/close", ['closing_cash' => 100])->assertForbidden();
        // وردية فرعه المشتركة يقدر يقفلها حتى لو غيره اللي فتحها
        $this->actingAs($t['cashier'], 'sanctum')->postJson("/api/shifts/$id/close", ['closing_cash' => 100])->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/shifts/$other/close", ['closing_cash' => 100])->assertOk();
    }

    public function test_sales_are_isolated_between_tenants_and_branches(): void
    {
        $alpha = $this->makeTenant('alpha');
        $beta = $this->makeTenant('beta');

        $this->openShift($alpha)->assertCreated();
        $id = $this->sell($alpha, 'cashier', [['variant_id' => $alpha['v1'], 'quantity' => 1]])->json('id');

        // عميل تاني
        $this->actingAs($beta['owner'], 'sanctum')->getJson('/api/sales')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($beta['owner'], 'sanctum')->getJson("/api/sales/$id")->assertNotFound();
        $this->actingAs($beta['owner'], 'sanctum')->postJson("/api/sales/$id/void", ['reason' => 'x'])->assertNotFound();

        // صنف عميل تاني
        $this->openShift($beta)->assertCreated();
        $this->sell($beta, 'cashier', [['variant_id' => $alpha['v1'], 'quantity' => 1]])->assertStatus(422);

        // نفس العميل، فرع تاني: مدير الفرع A يشوف فواتير A بس
        $this->actingAs($alpha['manager'], 'sanctum')->getJson('/api/sales')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($alpha['owner'], 'sanctum')->getJson('/api/sales?branch_id=' . $alpha['b'])->assertOk()->assertJsonPath('meta.total', 0);
    }
}

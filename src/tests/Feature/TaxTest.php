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
class TaxTest extends TestCase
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

    private function enableTax(array $t, float $rate = 14): void
    {
        $this->actingAs($t['owner'], 'sanctum')->putJson('/api/settings', ['settings' => ['tax' => ['enabled' => true, 'rate' => $rate]]])->assertOk();
    }

    public function test_tax_is_off_by_default_and_changes_nothing(): void
    {
        $t = $this->makeTenant('alpha');
        $this->openShift($t)->assertCreated();
        $r = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]])->assertCreated();
        $r->assertJsonPath('total', '100.00')->assertJsonPath('tax_total', '0.00');
        $this->assertNull($r->json('tax_rate'));
    }

    public function test_tax_is_extracted_from_inclusive_total_and_frozen_on_the_sale(): void
    {
        $t = $this->makeTenant('beta');
        $this->enableTax($t, 14);
        $this->openShift($t)->assertCreated();

        $s1 = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]])->assertCreated();
        // الإجمالي مابيتغيّرش (100) والضريبة المتضمَّنة = 100 × 14 / 114 = 12.28
        $this->assertEquals(100, (float) $s1->json('total'));
        $this->assertEquals(12.28, (float) $s1->json('tax_total'));
        $this->assertEquals(14, (float) $s1->json('tax_rate'));

        // تغيير النسبة بعدين مايأثرش على الفاتورة القديمة
        $this->enableTax($t, 5);
        $this->assertEquals(4.76, (float) $this->sell($t, 'cashier', [['variant_id' => $t['v2'], 'quantity' => 1]])->assertCreated()->json('tax_total'));
        $this->assertEquals(12.28, (float) $this->actingAs($t['owner'], 'sanctum')->getJson('/api/sales/' . $s1->json('id'))->assertOk()->json('tax_total'));

        $rc = $this->actingAs($t['owner'], 'sanctum')->getJson('/api/sales/' . $s1->json('id') . '/receipt')->assertOk();
        $rc->assertJsonPath('totals.tax', '12.28');
        $this->assertEquals(14.0, $rc->json('totals.tax_rate'));
    }

    public function test_shift_summary_and_tax_report_net_out_returns(): void
    {
        $t = $this->makeTenant('gamma');
        $this->enableTax($t, 14);
        $shiftId = $this->openShift($t, 'manager')->assertCreated()->json('id');
        $s = $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 2]])->assertCreated(); // 200 => ضريبة 24.56

        $this->actingAs($t['manager'], 'sanctum')->getJson("/api/shifts/$shiftId/summary")->assertOk()
            ->assertJsonPath('tax.collected', '24.56')->assertJsonPath('tax.returned', '0.00')->assertJsonPath('tax.net', '24.56');

        // مرتجع قطعة (100) => ضريبة مستردة 12.28
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/sales/' . $s->json('id') . '/refund', [
            'refund_method' => 'cash', 'items' => [['sale_item_id' => $s->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();

        $today = now()->toDateString();
        $r = $this->actingAs($t['owner'], 'sanctum')->getJson("/api/reports/tax?from=$today&to=$today")->assertOk();
        $r->assertJsonPath('totals.sales', '200.00')->assertJsonPath('totals.returns', '100.00')
            ->assertJsonPath('totals.tax', '24.56')->assertJsonPath('totals.tax_returned', '12.28')
            ->assertJsonPath('totals.net_tax', '12.28')->assertJsonPath('totals.net_sales_excl_tax', '87.72');

        // الكاشير مالوش صلاحية البيانات المالية
        $this->actingAs($t['cashier'], 'sanctum')->getJson("/api/reports/tax?from=$today&to=$today")->assertForbidden();
    }

    public function test_tax_rate_validation(): void
    {
        $t = $this->makeTenant('delta');
        $this->actingAs($t['owner'], 'sanctum')->putJson('/api/settings', ['settings' => ['tax' => ['rate' => 150]]])->assertStatus(422);
    }
}

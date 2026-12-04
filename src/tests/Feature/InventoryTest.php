<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Size;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    /** عميل فيه: مخزن رئيسي + فرعين، أونر، مدير فرع A، كاشير A، أمين مخزن، ومنتج بمتغيرين */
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
            $keeper = $mk('keeper', 'أمين مخزن');

            $wh = Warehouse::create(['name' => 'Main WH', 'code' => 'W1', 'is_main' => true]);
            $a = Branch::create(['name' => 'Branch A', 'code' => 'A']);
            $b = Branch::create(['name' => 'Branch B', 'code' => 'B']);

            $manager->branches()->attach($a->id);
            $cashier->branches()->attach($a->id);
            $keeper->warehouses()->attach($wh->id);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $c2 = Color::create(['name' => 'White', 'code' => 'WHT']);
            $cat = Category::create(['name' => 'Tees']);

            $res = $this->actingAs($owner->fresh(), 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id, $c2->id],
            ])->assertCreated();

            return [
                'tenant' => $tenant,
                'owner' => $owner->fresh(), 'manager' => $manager->fresh(),
                'cashier' => $cashier->fresh(), 'keeper' => $keeper->fresh(),
                'wh' => $wh->id, 'a' => $a->id, 'b' => $b->id,
                'v1' => $res->json('variants.0.id'), 'v2' => $res->json('variants.1.id'),
            ];
        });
    }

    private function receive(array $t, ?int $variant = null, int $qty = 10, string $type = 'warehouse', ?int $id = null)
    {
        return $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/receive', [
            'location' => ['type' => $type, 'id' => $id ?? $t['wh']],
            'supplier_name' => 'Supplier', 'invoice_ref' => 'INV-1',
            'items' => [['variant_id' => $variant ?? $t['v1'], 'quantity' => $qty, 'unit_cost' => 50]],
        ]);
    }

    private function qty(array $t, string $type, int $id, int $variant): int
    {
        return app(CurrentTenant::class)->runAs($t['tenant'], fn () => app(\App\Services\StockService::class)
            ->quantity(\App\Support\StockLocation::make($type, $id), $variant));
    }

    private function transferPayload(array $t, int $qty, string $toType = 'branch', ?int $toId = null): array
    {
        return [
            'from' => ['type' => 'warehouse', 'id' => $t['wh']],
            'to' => ['type' => $toType, 'id' => $toId ?? $t['a']],
            'items' => [['variant_id' => $t['v1'], 'quantity' => $qty]],
        ];
    }

    public function test_receiving_goods_increases_stock_and_logs_movement(): void
    {
        $t = $this->makeTenant('alpha');

        $res = $this->receive($t, null, 10)->assertCreated();
        $this->assertSame('REC-000001', $res->json('number'));
        $this->assertSame(10, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));

        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/inventory/movements')
            ->assertOk()->assertJsonPath('data.0.type', 'receipt')->assertJsonPath('data.0.quantity_after', 10);

        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/inventory')
            ->assertOk()->assertJsonPath('data.0.quantity', 10)->assertJsonPath('data.0.location.name', 'Main WH');
    }

    public function test_transfer_lifecycle_deducts_on_send_and_adds_on_receive(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);

        $res = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 4))
            ->assertCreated()->assertJsonPath('status', 'in_transit')->assertJsonPath('number', 'TR-000001');
        $id = $res->json('id');

        $this->assertSame(6, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));
        $this->assertSame(0, $this->qty($t, 'branch', $t['a'], $t['v1']));

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive")
            ->assertOk()->assertJsonPath('status', 'received')->assertJsonPath('has_discrepancy', false);

        $this->assertSame(4, $this->qty($t, 'branch', $t['a'], $t['v1']));
        $this->assertSame(6, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));
    }

    public function test_insufficient_stock_is_rejected_and_nothing_changes(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 3);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 5))
            ->assertStatus(422)->assertJsonPath('available', 3)->assertJsonPath('requested', 5);

        $this->assertSame(3, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));
        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/transfers')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_cancel_returns_stock_to_source(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);
        $id = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 4))->json('id');

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/cancel")
            ->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame(10, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));

        // مينفعش يتستلم بعد الإلغاء
        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive")->assertStatus(422);
        $this->assertSame(0, $this->qty($t, 'branch', $t['a'], $t['v1']));
    }

    public function test_partial_receive_flags_discrepancy(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);
        $id = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 5))->json('id');

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive", [
            'items' => [['variant_id' => $t['v1'], 'received_quantity' => 3]],
        ])->assertOk()->assertJsonPath('has_discrepancy', true)->assertJsonPath('items.0.received_quantity', 3);

        $this->assertSame(3, $this->qty($t, 'branch', $t['a'], $t['v1']));
    }

    public function test_cannot_receive_more_than_sent_or_twice(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);
        $id = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 5))->json('id');

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive", [
            'items' => [['variant_id' => $t['v1'], 'received_quantity' => 6]],
        ])->assertStatus(422);
        $this->assertSame(0, $this->qty($t, 'branch', $t['a'], $t['v1']));

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive")->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive")->assertStatus(422);
        $this->assertSame(5, $this->qty($t, 'branch', $t['a'], $t['v1']));
    }

    public function test_transfer_to_same_location_is_rejected(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);

        $this->actingAs($t['owner'], 'sanctum')
            ->postJson('/api/transfers', $this->transferPayload($t, 1, 'warehouse', $t['wh']))
            ->assertStatus(422);
    }

    public function test_adjust_set_change_and_validation(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);
        $base = ['location' => ['type' => 'warehouse', 'id' => $t['wh']], 'variant_id' => $t['v1']];

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'set', 'quantity' => 7, 'reason' => 'count'])
            ->assertOk()->assertJsonPath('quantity', 7)->assertJsonPath('changed', true);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'change', 'quantity' => -2, 'reason' => 'damaged', 'note' => 'torn'])
            ->assertOk()->assertJsonPath('quantity', 5);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'set', 'quantity' => 5, 'reason' => 'count'])
            ->assertOk()->assertJsonPath('changed', false);

        // سبب مطلوب
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'set', 'quantity' => 1])->assertStatus(422);
        // مينفعش ينزل تحت صفر
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'change', 'quantity' => -99, 'reason' => 'lost'])->assertStatus(422);
        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', $base + ['mode' => 'set', 'quantity' => -1, 'reason' => 'count'])->assertStatus(422);
        $this->assertSame(5, $this->qty($t, 'warehouse', $t['wh'], $t['v1']));
    }

    public function test_other_tenants_variants_and_locations_are_rejected(): void
    {
        $alpha = $this->makeTenant('alpha');
        $beta = $this->makeTenant('beta');

        // صنف عميل تاني
        $this->actingAs($alpha['owner'], 'sanctum')->postJson('/api/inventory/receive', [
            'location' => ['type' => 'warehouse', 'id' => $alpha['wh']],
            'items' => [['variant_id' => $beta['v1'], 'quantity' => 1]],
        ])->assertStatus(422);

        // مخزن عميل تاني
        $this->actingAs($alpha['owner'], 'sanctum')->postJson('/api/inventory/receive', [
            'location' => ['type' => 'warehouse', 'id' => $beta['wh']],
            'items' => [['variant_id' => $alpha['v1'], 'quantity' => 1]],
        ])->assertStatus(422);

        // بيانات المخزون والتحويلات متعزلة
        $this->receive($beta, null, 9)->assertCreated();
        $this->actingAs($alpha['owner'], 'sanctum')->getJson('/api/inventory?include_zero=1')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($alpha['owner'], 'sanctum')->getJson('/api/inventory/movements')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_branch_manager_only_sees_and_uses_own_branch(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);
        $this->receive($t, null, 5, 'branch', $t['b'])->assertCreated();

        // المدير مش مربوط بالمخزن => مينفعش يحول منه
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 1))->assertForbidden();

        // المدير يشوف الفرع A بس (فاضي)، ومش بيشوف فرع B ولا المخزن
        $this->actingAs($t['manager'], 'sanctum')->getJson('/api/inventory?include_zero=1')->assertOk()->assertJsonPath('meta.total', 0);

        // تحويل من المخزن إلى A، المدير يقدر يستلمه لكنه مش يقدر يستلم تحويل لفرع B
        $toA = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 2, 'branch', $t['a']))->json('id');
        $toB = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 2, 'branch', $t['b']))->json('id');

        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/transfers/$toB/receive")->assertForbidden();
        $this->actingAs($t['manager'], 'sanctum')->getJson("/api/transfers/$toB")->assertForbidden();
        $this->actingAs($t['manager'], 'sanctum')->postJson("/api/transfers/$toA/receive")->assertOk();

        $this->actingAs($t['manager'], 'sanctum')->getJson('/api/transfers')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame(2, $this->qty($t, 'branch', $t['a'], $t['v1']));
    }

    public function test_permissions_cashier_views_only_and_keeper_adjusts(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);

        $this->actingAs($t['cashier'], 'sanctum')->getJson('/api/inventory')->assertOk();
        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/transfers', $this->transferPayload($t, 1))->assertForbidden();
        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/inventory/receive', [])->assertForbidden();
        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/inventory/adjust', [])->assertForbidden();

        // مدير الفرع معندوش تسوية يدوية
        $this->actingAs($t['manager'], 'sanctum')->postJson('/api/inventory/adjust', [])->assertForbidden();

        $this->actingAs($t['keeper'], 'sanctum')->postJson('/api/inventory/adjust', [
            'location' => ['type' => 'warehouse', 'id' => $t['wh']], 'variant_id' => $t['v1'],
            'mode' => 'change', 'quantity' => 1, 'reason' => 'found',
        ])->assertOk()->assertJsonPath('quantity', 11);

        // أمين المخزن مش مربوط بالفرع B => ممنوع
        $this->actingAs($t['keeper'], 'sanctum')->postJson('/api/inventory/adjust', [
            'location' => ['type' => 'branch', 'id' => $t['b']], 'variant_id' => $t['v1'],
            'mode' => 'change', 'quantity' => 1, 'reason' => 'found',
        ])->assertForbidden();
    }

    public function test_stock_movements_are_immutable(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, null, 10);

        app(CurrentTenant::class)->runAs($t['tenant'], function () {
            $m = StockMovement::firstOrFail();

            try {
                $m->update(['quantity_change' => 999]);
                $this->fail('Update should be blocked.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }

            try {
                $m->delete();
                $this->fail('Delete should be blocked.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        });
    }

    public function test_inventory_filters_low_stock_and_search(): void
    {
        $t = $this->makeTenant('alpha');
        $this->receive($t, $t['v1'], 2);
        $this->receive($t, $t['v2'], 20);

        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/inventory?max_quantity=5')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.quantity', 2);

        $this->actingAs($t['owner'], 'sanctum')->getJson('/api/inventory?search=Tee')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }
}

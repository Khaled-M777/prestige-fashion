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
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    /** عميل: أونر، مخزن، فرعين A/B، منتج بمتغيرين (v1,v2)، رصيد 10 من v1 في الفرع A */
    private function makeTenant(string $slug = 'alpha'): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'currency' => 'EGP']);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $owner = User::forceCreate(['name' => 'Owner', 'email' => "owner@$slug.test", 'password' => 'password123', 'is_owner' => true]);

            $wh = Warehouse::create(['name' => 'WH', 'code' => 'W1', 'is_main' => true]);
            $a = Branch::create(['name' => 'Branch A', 'code' => 'A']);
            $b = Branch::create(['name' => 'Branch B', 'code' => 'B']);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $c2 = Color::create(['name' => 'White', 'code' => 'WHT']);
            $cat = Category::create(['name' => 'Tees']);

            $ownerFresh = $owner->fresh();
            $res = $this->actingAs($ownerFresh, 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id, $c2->id],
            ])->assertCreated();

            $t = [
                'tenant' => $tenant, 'owner' => $ownerFresh,
                'wh' => $wh->id, 'a' => $a->id, 'b' => $b->id,
                'product' => $res->json('id'), 'v1' => $res->json('variants.0.id'), 'v2' => $res->json('variants.1.id'),
            ];

            $this->receive($t, 'branch', $a->id, $t['v1'], 10);

            return $t;
        });
    }

    private function receive(array $t, string $type, int $id, int $variant, int $qty)
    {
        return $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/receive', [
            'location' => ['type' => $type, 'id' => $id],
            'items' => [['variant_id' => $variant, 'quantity' => $qty]],
        ]);
    }

    public function test_branch_with_stock_cannot_be_deleted_until_emptied(): void
    {
        $t = $this->makeTenant();

        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/branches/' . $t['a'])->assertStatus(422);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/inventory/adjust', [
            'location' => ['type' => 'branch', 'id' => $t['a']], 'variant_id' => $t['v1'],
            'mode' => 'set', 'quantity' => 0, 'reason' => 'count',
        ])->assertOk();

        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/branches/' . $t['a'])->assertOk();
    }

    public function test_branch_with_open_shift_cannot_be_deleted(): void
    {
        $t = $this->makeTenant();

        $shift = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $t['b'], 'opening_cash' => 0])
            ->assertCreated()->json('id');

        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/branches/' . $t['b'])->assertStatus(422);

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/shifts/$shift/close", ['closing_cash' => 0])->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/branches/' . $t['b'])->assertOk();
    }

    public function test_warehouse_with_in_transit_transfer_cannot_be_deleted(): void
    {
        $t = $this->makeTenant();
        $this->receive($t, 'warehouse', $t['wh'], $t['v1'], 10)->assertCreated();

        $id = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', [
            'from' => ['type' => 'warehouse', 'id' => $t['wh']], 'to' => ['type' => 'branch', 'id' => $t['b']],
            'items' => [['variant_id' => $t['v1'], 'quantity' => 10]],
        ])->assertCreated()->json('id');

        // رصيد المخزن صفر لكن التحويل لسه في الطريق
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/warehouses/' . $t['wh'])->assertStatus(422);

        $this->actingAs($t['owner'], 'sanctum')->postJson("/api/transfers/$id/receive")->assertOk();
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/warehouses/' . $t['wh'])->assertOk();
    }

    public function test_variant_and_product_with_stock_cannot_be_deleted(): void
    {
        $t = $this->makeTenant();

        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/variants/' . $t['v1'])->assertStatus(422);
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/products/' . $t['product'])->assertStatus(422);

        // المتغير اللي ملوش رصيد يتحذف عادي
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/variants/' . $t['v2'])->assertOk();
    }

    public function test_deleted_variants_are_rejected_in_stock_operations(): void
    {
        $t = $this->makeTenant();
        $this->actingAs($t['owner'], 'sanctum')->deleteJson('/api/variants/' . $t['v2'])->assertOk();

        $this->receive($t, 'branch', $t['a'], $t['v2'], 5)->assertStatus(422);

        $this->actingAs($t['owner'], 'sanctum')->postJson('/api/transfers', [
            'from' => ['type' => 'branch', 'id' => $t['a']], 'to' => ['type' => 'branch', 'id' => $t['b']],
            'items' => [['variant_id' => $t['v2'], 'quantity' => 1]],
        ])->assertStatus(422);
    }

    public function test_login_is_locked_after_repeated_failures(): void
    {
        $this->makeTenant();
        $bad = ['store' => 'alpha', 'username' => 'owner', 'password' => 'wrong'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', $bad)->assertStatus(422);
        }

        $this->postJson('/api/auth/login', $bad)->assertStatus(429)->assertJsonStructure(['retry_after']);
        // حتى الباسورد الصح مرفوض أثناء القفل
        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123'])->assertStatus(429);
    }

    public function test_successful_login_resets_the_failure_counter(): void
    {
        $this->makeTenant();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123'])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'wrong'])->assertStatus(422);
        }
    }

    public function test_tokens_expire_and_logout_all_revokes_every_device(): void
    {
        $this->makeTenant();
        $creds = ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123'];

        $this->postJson('/api/auth/login', $creds)->assertOk();
        $token = $this->postJson('/api/auth/login', $creds + ['device_name' => 'phone'])->json('token');

        $this->assertSame(2, PersonalAccessToken::count());
        $expires = PersonalAccessToken::first()->expires_at;
        $this->assertTrue($expires->between(now()->addDays(13), now()->addDays(15)));

        $this->withHeader('Authorization', 'Bearer ' . $token)->postJson('/api/auth/logout-all')->assertOk();
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_validation_messages_follow_tenant_language(): void
    {
        $t = $this->makeTenant();

        $res = $this->actingAs($t['owner'], 'sanctum')->postJson('/api/branches', [])->assertStatus(422);
        $this->assertSame('الاسم مطلوب.', $res->json('errors.name.0'));
    }
}

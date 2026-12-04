<?php

namespace Tests\Feature;

use App\Models\AuditLog;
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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    /** سعر 100، تكلفة 40، فرع A فيه 20 قطعة */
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
            $manager->branches()->attach($a->id);
            $cashier->branches()->attach($a->id);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $cat = Category::create(['name' => 'Tees']);

            $o = $owner->fresh();
            $res = $this->actingAs($o, 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100, 'cost_price' => 40,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id],
            ])->assertCreated();

            $this->actingAs($o, 'sanctum')->postJson('/api/inventory/receive', [
                'location' => ['type' => 'branch', 'id' => $a->id],
                'items' => [['variant_id' => $res->json('variants.0.id'), 'quantity' => 20]],
            ])->assertCreated();

            return [
                'tenant' => $tenant, 'owner' => $o, 'manager' => $manager->fresh(), 'cashier' => $cashier->fresh(),
                'a' => $a->id, 'product' => $res->json('id'), 'v1' => $res->json('variants.0.id'),
            ];
        });
    }

    private function req(array $t, string $who, string $method, string $url, array $body = [])
    {
        return $this->actingAs($t[$who], 'sanctum')->json($method, $url, $body);
    }

    private function logs(array $t, string $query = '')
    {
        return $this->req($t, 'owner', 'get', '/api/audit-logs' . ($query ? "?$query" : ''))->assertOk();
    }

    private function open(array $t, string $who, float $cash = 0)
    {
        return $this->req($t, $who, 'post', '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => $cash])->assertCreated();
    }

    private function sell(array $t, string $who, array $item, float $pay)
    {
        return $this->req($t, $who, 'post', '/api/sales', [
            'items' => [['variant_id' => $t['v1'], 'quantity' => 1] + $item], 'payments' => [['method' => 'cash', 'amount' => $pay]],
        ]);
    }

    public function test_product_creation_and_price_change_are_recorded_with_old_and_new(): void
    {
        $t = $this->makeTenant();

        $this->logs($t, 'subject_type=product&event=created')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject.label', 'Tee')->assertJsonPath('data.0.user.name', 'Owner');

        $this->req($t, 'owner', 'put', '/api/products/' . $t['product'], ['sale_price' => 120])->assertOk();

        $this->logs($t, 'subject_type=product&event=updated')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.old.sale_price', '100.00')->assertJsonPath('data.0.new.sale_price', '120.00')
            ->assertJsonPath('data.0.subject.id', $t['product']);

        // تعديل متغير (سعر/باركود) وحذف
        $this->req($t, 'owner', 'put', '/api/variants/' . $t['v1'], ['sale_price' => 130])->assertOk();
        $this->logs($t, 'subject_type=product_variant&event=updated')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.new.sale_price', '130.00');

        // إنشاء المتغيرات مع المنتج مش بيتسجل واحد واحد
        $this->logs($t, 'subject_type=product_variant&event=created')->assertJsonCount(0, 'data');

        // تعديل بنفس القيمة مايسجلش
        $this->req($t, 'owner', 'put', '/api/products/' . $t['product'], ['sale_price' => 120])->assertOk();
        $this->logs($t, 'subject_type=product&event=updated')->assertJsonCount(1, 'data');
    }

    public function test_only_permitted_users_can_read_the_log(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'manager', 'get', '/api/audit-logs')->assertForbidden();
        $this->req($t, 'cashier', 'get', '/api/audit-logs')->assertForbidden();
        $this->req($t, 'owner', 'get', '/api/audit-logs?from=2026-01-01&to=2028-12-31')->assertStatus(422); // أطول من سنة
    }

    public function test_branch_changes_and_deletion_are_recorded(): void
    {
        $t = $this->makeTenant();
        $id = $this->req($t, 'owner', 'post', '/api/branches', ['name' => 'New Branch', 'code' => 'NB'])->assertCreated()->json('id');
        $this->req($t, 'owner', 'put', "/api/branches/$id", ['name' => 'Renamed'])->assertOk();
        $this->req($t, 'owner', 'delete', "/api/branches/$id")->assertOk();

        $events = array_column($this->logs($t, "subject_type=branch&subject_id=$id")->json('data'), 'event');
        $this->assertSame(['deleted', 'updated', 'created'], $events);
        $this->logs($t, 'search=Renamed')->assertJsonCount(2, 'data');
    }

    public function test_user_access_changes_and_password_reset_are_recorded_without_the_password(): void
    {
        $t = $this->makeTenant();
        $roleId = DB::table('roles')->where('name', 'كاشير')->where('tenant_id', $t['tenant']->id)->value('id');
        $mgrRole = DB::table('roles')->where('name', 'مدير فرع')->where('tenant_id', $t['tenant']->id)->value('id');

        $uid = $this->req($t, 'owner', 'post', '/api/users', [
            'name' => 'New', 'username' => 'new', 'password' => 'secret123', 'role_ids' => [$roleId], 'branch_ids' => [$t['a']],
        ])->assertCreated()->json('id');

        $this->req($t, 'owner', 'put', "/api/users/$uid", ['role_ids' => [$mgrRole]])->assertOk();
        $this->req($t, 'owner', 'put', "/api/users/$uid", ['password' => 'another123'])->assertOk();

        $changed = $this->logs($t, 'event=user_access_changed')->assertJsonCount(1, 'data');
        $changed->assertJsonPath('data.0.old.roles.0', 'كاشير')->assertJsonPath('data.0.new.roles.0', 'مدير فرع');
        $this->logs($t, 'event=password_reset')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject.id', $uid);
        $this->logs($t, 'event=user_access_set')->assertJsonCount(1, 'data');

        // لا كلمة سر ولا هاش في أي سجل
        $blob = AuditLog::withoutGlobalScopes()->get()->map(fn ($l) => json_encode([$l->old_values, $l->new_values]))->implode('');
        $this->assertStringNotContainsString('password', $blob);
        $this->assertStringNotContainsString('$2y$', $blob);

        // إيقاف الحساب بيتسجل
        $this->req($t, 'owner', 'put', "/api/users/$uid", ['is_active' => false])->assertOk();
        $this->logs($t, "subject_type=user&subject_id=$uid&event=updated")->assertJsonPath('data.0.new.is_active', false);
    }

    public function test_weak_passwords_are_rejected(): void
    {
        $t = $this->makeTenant();
        $base = ['name' => 'X', 'username' => 'xuser'];
        $this->req($t, 'owner', 'post', '/api/users', $base + ['password' => '12345678'])->assertStatus(422);
        $this->req($t, 'owner', 'post', '/api/users', $base + ['password' => 'abcdefgh'])->assertStatus(422);
        $this->req($t, 'owner', 'post', '/api/users', $base + ['password' => 'ab12'])->assertStatus(422);
        $this->req($t, 'owner', 'post', '/api/users', $base + ['password' => 'abcd1234'])->assertCreated();
    }

    public function test_role_changes_are_recorded(): void
    {
        $t = $this->makeTenant();
        $id = $this->req($t, 'owner', 'post', '/api/roles', ['name' => 'Custom', 'permissions' => ['sales.view']])->assertCreated()->json('id');
        $this->req($t, 'owner', 'put', "/api/roles/$id", ['permissions' => ['sales.view', 'sales.void']])->assertOk();
        $this->req($t, 'owner', 'put', "/api/roles/$id", ['permissions' => ['sales.view', 'sales.void']])->assertOk(); // بدون تغيير
        $this->req($t, 'owner', 'delete', "/api/roles/$id")->assertOk();

        $this->logs($t, 'event=role_created')->assertJsonPath('data.0.new.permissions.0', 'sales.view');
        $this->logs($t, 'event=role_updated')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.old.permissions', ['sales.view'])->assertJsonPath('data.0.new.permissions', ['sales.void', 'sales.view'] === [] ? [] : ['sales.view', 'sales.void']);
        $this->logs($t, 'event=role_deleted')->assertJsonCount(1, 'data');
    }

    public function test_discounts_voids_refunds_and_shift_differences_are_recorded(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', 100);

        $this->sell($t, 'owner', [], 100)->assertCreated();                              // عادي: لا تسجيل
        $this->logs($t, 'event=sale_discount')->assertJsonCount(0, 'data');

        $disc = $this->sell($t, 'owner', ['discount' => 10], 90)->assertCreated();
        $this->sell($t, 'owner', ['unit_price' => 80], 80)->assertCreated();
        $this->logs($t, 'event=sale_discount')->assertJsonCount(2, 'data');

        $this->req($t, 'owner', 'post', '/api/sales/' . $disc->json('id') . '/void', ['reason' => 'customer left'])->assertOk();
        $this->logs($t, 'event=sale_voided')->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', 'customer left');

        $sale = $this->sell($t, 'owner', [], 100)->assertCreated();
        $this->req($t, 'owner', 'post', '/api/sales/' . $sale->json('id') . '/refund', [
            'refund_method' => 'cash', 'reason' => 'wrong size', 'items' => [['sale_item_id' => $sale->json('items.0.id'), 'quantity' => 1]],
        ])->assertCreated();
        $this->logs($t, 'event=sale_refunded')->assertJsonCount(1, 'data')->assertJsonPath('data.0.new.amount', '100.00');

        $shiftId = $this->req($t, 'owner', 'get', '/api/shifts/current')->json('shift.id');
        $this->req($t, 'owner', 'post', "/api/shifts/$shiftId/close", ['closing_cash' => 250])->assertOk();
        $this->logs($t, 'event=shift_closed')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.new.expected_cash', '280.00')->assertJsonPath('data.0.new.difference', '-30.00');
    }

    public function test_customer_credit_limit_change_is_recorded_but_balance_movements_are_not(): void
    {
        $t = $this->makeTenant();
        $id = $this->req($t, 'owner', 'post', '/api/customers', ['name' => 'Ali', 'credit_limit' => 500])->assertCreated()->json('id');
        $this->req($t, 'owner', 'put', "/api/customers/$id", ['credit_limit' => 900])->assertOk();
        $this->req($t, 'owner', 'post', "/api/customers/$id/adjust", ['amount' => 50, 'note' => 'opening'])->assertOk();

        $this->logs($t, "subject_type=customer&event=updated")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.old.credit_limit', '500.00')->assertJsonPath('data.0.new.credit_limit', '900.00');
    }

    public function test_login_events_and_lockout_are_recorded(): void
    {
        $t = $this->makeTenant();

        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123', 'device_name' => 'till-1'])->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'cashier', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'cashier', 'password' => 'wrong'])->assertStatus(429);
        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'nobody', 'password' => 'wrong'])->assertStatus(422); // مستخدم مش موجود: لا سجل

        $this->logs($t, 'event=login')->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', 'till-1');
        $this->logs($t, 'event=login_failed')->assertJsonCount(5, 'data');
        $this->logs($t, 'event=login_locked')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject.label', 'Cashier');
    }

    public function test_change_password_flow(): void
    {
        $t = $this->makeTenant();
        $login = fn (string $pw) => $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'cashier', 'password' => $pw]);
        $t1 = $login('password123')->assertOk()->json('token');
        $t2 = $login('password123')->assertOk()->json('token');
        $this->assertSame(2, DB::table('personal_access_tokens')->count());

        $call = function (string $token, array $body) {
            $this->app['auth']->forgetGuards();

            return $this->withToken($token)->postJson('/api/auth/change-password', $body);
        };

        $call($t1, ['current_password' => 'nope', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertStatus(422);
        $call($t1, ['current_password' => 'password123', 'password' => 'password123', 'password_confirmation' => 'password123'])->assertStatus(422);
        $call($t1, ['current_password' => 'password123', 'password' => 'weakweak', 'password_confirmation' => 'weakweak'])->assertStatus(422);
        $call($t1, ['current_password' => 'password123', 'password' => 'newpass123', 'password_confirmation' => 'different1'])->assertStatus(422);
        $call($t1, ['current_password' => 'password123', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();

        // الجهاز الحالي فضل شغال والتاني اتقفل
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($t2)->getJson('/api/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($t1)->getJson('/api/auth/me')->assertOk();
        $this->flushHeaders();

        $login('password123')->assertStatus(422);
        $login('newpass123')->assertOk();

        $this->logs($t, 'event=password_changed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject.label', 'Cashier');
    }

    public function test_logs_are_isolated_between_tenants_and_immutable(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        // البحث بيلاقي المنتج Tee (والقسم Tees كمان بقى بيتسجّل في السجل)
        $found = array_column(array_column($this->logs($b, 'search=Tee')->json('data'), 'subject'), 'label');
        $this->assertContains('Tee', $found);
        $ids = array_column($this->logs($a)->json('data'), 'id');
        $idsB = array_column($this->logs($b)->json('data'), 'id');
        $this->assertEmpty(array_intersect($ids, $idsB));
        $this->assertNotEmpty($ids);
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->whereIn('id', $idsB)->where('tenant_id', $a['tenant']->id)->count());

        $row = AuditLog::withoutGlobalScopes()->first();
        $this->expectException(\LogicException::class);
        $row->delete();
    }
}

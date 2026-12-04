<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/** مزايا السيستم لكل محل من إدارة المنصة: الميزة المقفولة بتختفي وبتترفض من السيرفر حتى للأونر */
class FeaturesTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    private function admin(): User
    {
        return User::forceCreate(['name' => 'Admin', 'email' => 'admin@platform.test', 'password' => 'adminpass1234', 'is_super_admin' => true, 'is_owner' => false, 'is_active' => true]);
    }

    private function setFeatures(User $admin, int $tid, array $features)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($admin, 'sanctum')->putJson("/api/admin/tenants/$tid", ['features' => $features]);
    }

    public function test_all_features_are_on_by_default(): void
    {
        $t = $this->makeTenant();
        $me = $this->req($t, 'owner', 'get', '/api/auth/me')->assertOk();
        $this->assertEqualsCanonicalizing(Features::keys(), $me->json('features'));
        $this->assertContains('online_orders.view', $me->json('permissions'));
        $this->req($t, 'owner', 'get', '/api/online-orders')->assertOk();
    }

    public function test_disabled_features_are_hidden_and_blocked_even_for_the_owner(): void
    {
        $t = $this->makeTenant();
        $key = $this->req($t, 'owner', 'post', '/api/online-settings/keys', ['name' => 'Website'])->assertCreated()->json('key');
        $admin = $this->admin();
        $tid = $t['tenant']->id;

        $keep = array_values(array_diff(Features::keys(), ['online', 'promotions', 'warehouses', 'multi_branch', 'transfers', 'expenses']));
        $this->setFeatures($admin, $tid, $keep)->assertOk()->assertJsonPath('features', $keep);

        $me = $this->req($t, 'owner', 'get', '/api/auth/me')->assertOk();
        $this->assertEqualsCanonicalizing($keep, $me->json('features'));
        foreach (['online_orders.view', 'promotions.view', 'warehouses.view', 'expenses.view', 'inventory.transfer'] as $p) {
            $this->assertNotContains($p, $me->json('permissions'), $p);
        }
        $this->assertContains('sales.create', $me->json('permissions'));
        $this->assertSame([], $me->json('warehouses'));

        // السيرفر بيرفض حتى للأونر
        $this->req($t, 'owner', 'get', '/api/online-orders')->assertForbidden();
        $this->req($t, 'owner', 'get', '/api/promotions')->assertForbidden();
        $this->req($t, 'owner', 'get', '/api/expenses')->assertForbidden();
        $this->req($t, 'owner', 'get', '/api/warehouses')->assertForbidden();
        $this->req($t, 'owner', 'post', '/api/transfers', [])->assertForbidden();
        $this->req($t, 'owner', 'get', '/api/online-settings')->assertForbidden()->assertJsonPath('code', 'feature_disabled');
        // ومفتاح الموقع بيترفض
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-Store-Key' => $key])->getJson('/api/storefront/v1/products')->assertForbidden();
        $this->flushHeaders();

        // من غير فروع متعددة: مفيش فرع جديد
        $this->req($t, 'owner', 'post', '/api/branches', ['name' => 'C', 'code' => 'C'])->assertStatus(422);

        // شاشة الأدوار مابتعرضش صلاحيات المزايا المقفولة
        $groups = $this->req($t, 'owner', 'get', '/api/permissions')->assertOk()->json();
        $this->assertArrayNotHasKey('online_orders', $groups);
        $this->assertArrayNotHasKey('promotions', $groups);
        $this->assertArrayHasKey('sales', $groups);

        // الأساسي شغال عادي
        $this->req($t, 'owner', 'get', '/api/products')->assertOk();
        $this->req($t, 'cashier', 'get', '/api/auth/me')->assertOk();

        // نرجّعها: كله يرجع
        $this->setFeatures($admin, $tid, Features::keys())->assertOk();
        $this->req($t, 'owner', 'get', '/api/online-orders')->assertOk();
        $this->req($t, 'owner', 'get', '/api/promotions')->assertOk();
    }

    public function test_catalog_validation_and_isolation(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');
        $admin = $this->admin();
        $this->app['auth']->forgetGuards();
        $cat = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/features')->assertOk();
        $this->assertCount(count(Features::keys()), $cat->json('features'));
        $this->assertSame('basic', $cat->json('plans.0.key'));

        $this->setFeatures($admin, $a['tenant']->id, ['nope'])->assertStatus(422);
        $this->setFeatures($admin, $a['tenant']->id, [])->assertOk()->assertJsonPath('features', []);

        // محل تاني مايتأثرش
        $this->req($b, 'owner', 'get', '/api/expenses')->assertOk();
        $this->req($a, 'owner', 'get', '/api/expenses')->assertForbidden();

        // المحل نفسه مايقدرش يفتح المزايا لنفسه
        $this->req($a, 'owner', 'put', '/api/admin/tenants/' . $a['tenant']->id, ['features' => Features::keys()])->assertForbidden();
    }
}

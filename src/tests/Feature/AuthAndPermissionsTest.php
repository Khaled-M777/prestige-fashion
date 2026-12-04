<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** ينشئ عميل بأدواره الافتراضية ومعاه أونر وكاشير وفرع */
    private function makeTenant(string $slug): array
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug]);
        DefaultRoles::createFor($tenant);

        return app(CurrentTenant::class)->runAs($tenant, function () use ($tenant, $slug) {
            $owner = User::forceCreate([
                'name' => 'Owner', 'email' => "owner@$slug.test", 'password' => 'password123', 'is_owner' => true,
            ]);

            $cashier = User::forceCreate([
                'name' => 'Cashier', 'email' => "cashier@$slug.test", 'password' => 'password123', 'is_owner' => false,
            ]);
            $cashier->assignRole('كاشير');

            $branch = Branch::create(['name' => 'Main', 'code' => 'B1']);
            $cashier->branches()->attach($branch->id);

            return [
                'tenant' => $tenant,
                'owner' => $owner->fresh(),
                'cashier' => $cashier->fresh(),
                'branch' => $branch,
            ];
        });
    }

    public function test_login_returns_token_and_permissions(): void
    {
        $this->makeTenant('alpha');

        $res = $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123']);

        $res->assertOk()->assertJsonPath('user.is_owner', true);
        $this->assertNotEmpty($res->json('token'));
        $this->assertContains('sales.create', $res->json('user.permissions'));
    }

    public function test_cashier_login_only_gets_cashier_permissions_and_own_branches(): void
    {
        $this->makeTenant('alpha');

        $res = $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'cashier', 'password' => 'password123'])->assertOk();

        $this->assertContains('sales.create', $res->json('user.permissions'));
        $this->assertNotContains('roles.manage', $res->json('user.permissions'));
        $this->assertNotContains('sales.void', $res->json('user.permissions'));
        $this->assertCount(1, $res->json('user.branches'));
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->makeTenant('alpha');

        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'nope'])
            ->assertStatus(422);
    }

    public function test_suspended_tenant_cannot_login(): void
    {
        $data = $this->makeTenant('alpha');
        $data['tenant']->update(['status' => 'suspended']);

        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'password123'])
            ->assertStatus(403);
    }

    public function test_cashier_cannot_manage_roles_but_owner_can(): void
    {
        $data = $this->makeTenant('alpha');

        $this->actingAs($data['cashier'], 'sanctum')->getJson('/api/roles')->assertStatus(403);
        $this->actingAs($data['owner'], 'sanctum')->getJson('/api/roles')->assertOk();
    }

    public function test_roles_are_isolated_between_tenants(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $this->actingAs($a['owner'], 'sanctum')
            ->postJson('/api/roles', ['name' => 'مشرف', 'permissions' => ['products.view']])
            ->assertCreated();

        $names = collect($this->actingAs($b['owner'], 'sanctum')->getJson('/api/roles')->assertOk()->json())->pluck('name');

        $this->assertNotContains('مشرف', $names->all());
        $this->assertContains('كاشير', $names->all()); // أدوار beta الافتراضية موجودة
    }

    public function test_non_owner_cannot_grant_permissions_they_do_not_have(): void
    {
        $a = $this->makeTenant('alpha');

        // الكاشير ياخد صلاحية إدارة الأدوار بس، من غير التقارير المالية
        app(CurrentTenant::class)->runAs($a['tenant'], fn () => $a['cashier']->givePermissionTo('roles.manage'));

        $this->actingAs($a['cashier']->fresh(), 'sanctum')
            ->postJson('/api/roles', ['name' => 'تصعيد', 'permissions' => ['reports.financial']])
            ->assertStatus(403);
    }

    public function test_user_cannot_be_given_a_role_from_another_tenant(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $foreignRoleId = Role::where('tenant_id', $b['tenant']->id)->value('id');

        $this->actingAs($a['owner'], 'sanctum')
            ->postJson('/api/users', [
                'name' => 'X', 'username' => 'xuser', 'password' => 'password123',
                'role_ids' => [$foreignRoleId],
            ])
            ->assertStatus(422);
    }

    public function test_owner_cannot_touch_users_of_another_tenant(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        $this->actingAs($a['owner'], 'sanctum')
            ->putJson('/api/users/' . $b['cashier']->id, ['name' => 'Hacked'])
            ->assertStatus(404);
    }

    public function test_owner_can_create_a_cashier_with_a_branch_and_role(): void
    {
        $a = $this->makeTenant('alpha');
        $roleId = Role::where('tenant_id', $a['tenant']->id)->where('name', 'كاشير')->value('id');

        $res = $this->actingAs($a['owner'], 'sanctum')
            ->postJson('/api/users', [
                'name' => 'New Cashier', 'username' => 'new', 'password' => 'password123',
                'role_ids' => [$roleId], 'branch_ids' => [$a['branch']->id],
            ])
            ->assertCreated();

        $this->assertSame(['كاشير'], $res->json('roles'));
        $this->assertSame([$a['branch']->id], $res->json('branch_ids'));
        $this->assertFalse($res->json('is_owner'));
    }
}

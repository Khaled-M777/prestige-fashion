<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin', 'email' => 'admin@platform.test', 'password' => 'adminpass1234',
            'is_super_admin' => true, 'is_owner' => false, 'is_active' => true,
        ]);
    }

    private function createStore(User $admin, array $extra = [])
    {
        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/tenants', array_merge([
            'name' => 'Nour Fashion',
            'plan' => 'basic',
            'subscription_ends_at' => now()->addMonth()->toDateString(),
            'max_branches' => 2,
            'owner' => ['name' => 'Nour', 'username' => 'nour', 'password' => 'secret123', 'phone' => '0100'],
            'branches' => ['فرع وسط البلد', 'فرع المهندسين'],
        ], $extra));
    }

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_admin_creates_a_ready_store_and_its_owner_can_work(): void
    {
        $admin = $this->admin();
        $res = $this->createStore($admin)->assertCreated();
        $res->assertJsonPath('name', 'Nour Fashion')->assertJsonPath('slug', 'nour-fashion')
            ->assertJsonPath('subscription.state', 'active')->assertJsonPath('subscription.max_branches', 2);

        $tid = $res->json('id');
        $this->assertSame(2, DB::table('branches')->where('tenant_id', $tid)->count());
        $this->assertSame(1, DB::table('warehouses')->where('tenant_id', $tid)->where('is_main', true)->count());
        $this->assertSame(4, DB::table('roles')->where('tenant_id', $tid)->count());

        $this->fresh();
        $login = $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'secret123'])->assertOk();
        $login->assertJsonPath('user.is_owner', true)->assertJsonPath('user.tenant.subscription.state', 'active');
        $this->assertCount(2, $login->json('user.branches'));

        $this->fresh();
        $this->withToken($login->json('token'))->getJson('/api/branches')->assertOk()->assertJsonCount(2);

        // كود المحل مايتكررش
        $this->fresh();
        $this->createStore($admin, ['name' => 'Other', 'slug' => 'nour-fashion'])->assertStatus(422);
    }

    public function test_admin_and_store_accounts_cannot_cross(): void
    {
        $admin = $this->admin();
        $this->createStore($admin)->assertCreated();
        $owner = User::withoutGlobalScopes()->where('username', 'nour')->first();

        $this->fresh();
        $this->actingAs($owner, 'sanctum')->getJson('/api/admin/tenants')->assertForbidden();
        $this->fresh();
        $this->actingAs($admin, 'sanctum')->getJson('/api/products')->assertForbidden();

        // حساب الأدمن بيسجل دخول وبيجيب بياناته من auth/me
        $this->fresh();
        $token = $this->postJson('/api/auth/login', ['username' => 'admin', 'password' => 'adminpass1234'])
            ->assertOk()->assertJsonPath('user.is_super_admin', true)->json('token');
        $this->fresh();
        $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('is_super_admin', true);
        $this->fresh();
        $this->withToken($token)->getJson('/api/admin/overview')->assertOk()->assertJsonPath('tenants', 1);
    }

    public function test_suspend_blocks_immediately_and_activate_restores(): void
    {
        $admin = $this->admin();
        $tid = $this->createStore($admin)->assertCreated()->json('id');

        $this->fresh();
        $token = $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'secret123'])->json('token');

        $this->fresh();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/tenants/{$tid}", ['status' => 'suspended'])->assertOk()
            ->assertJsonPath('subscription.state', 'suspended');

        $this->fresh();
        $this->withToken($token)->getJson('/api/branches')->assertForbidden();
        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'secret123'])->assertForbidden();

        $this->fresh();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/tenants/{$tid}", ['status' => 'active'])->assertOk();
        $this->fresh();
        $this->withToken($token)->getJson('/api/branches')->assertOk();

        // اللي بيتعمل من إدارة المنصة مابيتسجلش في سجل عمليات المتجر خالص
        $this->assertFalse(DB::table('audit_logs')->where('tenant_id', $tid)->where('event', 'like', 'platform%')->exists());
        $admins = DB::table('users')->where('is_super_admin', true)->pluck('id');
        $this->assertFalse(DB::table('audit_logs')->where('tenant_id', $tid)->whereIn('user_id', $admins)->exists());
    }

    public function test_expiry_grace_period_and_extend(): void
    {
        $admin = $this->admin();
        $tid = $this->createStore($admin)->assertCreated()->json('id');
        $tenant = Tenant::find($tid);
        $login = fn () => $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'secret123']);

        // انتهى من يومين: فترة سماح، شغال مع تنبيه
        $tenant->update(['subscription_ends_at' => now()->subDays(2)->toDateString()]);
        $this->fresh();
        $login()->assertOk()->assertJsonPath('user.tenant.subscription.state', 'grace')->assertJsonPath('user.tenant.subscription.days_left', -2);

        // عدّى فترة السماح: مقفول
        $tenant->update(['subscription_ends_at' => now()->subDays(Tenant::GRACE_DAYS + 1)->toDateString()]);
        $this->fresh();
        $login()->assertForbidden();

        // تجديد 3 شهور من النهارده (لأنه كان منتهي)
        $this->fresh();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/extend", ['months' => 3])->assertOk()
            ->assertJsonPath('subscription.ends_at', now()->startOfDay()->addMonthsNoOverflow(3)->toDateString())
            ->assertJsonPath('subscription.state', 'active');
        $this->fresh();
        $login()->assertOk();

        // تجديد تاني بيتزوّد على تاريخ الانتهاء نفسه
        $this->fresh();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/extend", ['months' => 1])->assertOk()
            ->assertJsonPath('subscription.ends_at', now()->startOfDay()->addMonthsNoOverflow(3)->addMonthsNoOverflow(1)->toDateString());
    }

    public function test_branch_limit_and_owner_password_reset(): void
    {
        $admin = $this->admin();
        $tid = $this->createStore($admin)->assertCreated()->json('id');
        $owner = User::withoutGlobalScopes()->where('username', 'nour')->first();

        $this->fresh();
        $this->actingAs($owner, 'sanctum')->postJson('/api/branches', ['name' => 'Third', 'code' => 'BR3'])->assertStatus(422);
        $this->fresh();
        $this->actingAs($owner, 'sanctum')->postJson('/api/branches', ['name' => 'Third', 'code' => 'BR3', 'is_active' => false])->assertCreated();

        $this->fresh();
        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/tenants/{$tid}", ['max_branches' => 3])->assertOk();
        $this->fresh();
        $this->actingAs($owner, 'sanctum')->postJson('/api/branches', ['name' => 'Fourth', 'code' => 'BR4'])->assertCreated();

        // إعادة تعيين كلمة سر الأونر
        $this->fresh();
        $old = $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'secret123'])->json('token');
        $this->fresh();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/owner-password", ['password' => 'weak'])->assertStatus(422);
        $this->fresh();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/owner-password", ['password' => 'brandnew99'])->assertOk();

        $this->fresh();
        $this->withToken($old)->getJson('/api/auth/me')->assertUnauthorized();
        $this->fresh();
        $this->flushHeaders();
        $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'nour', 'password' => 'brandnew99'])->assertOk();
    }

    public function test_login_is_store_code_plus_username(): void
    {
        $admin = $this->admin();
        $this->createStore($admin, ['slug' => 'Nour', 'owner' => ['name' => 'K', 'username' => 'Khaled', 'password' => 'qdjfs8466']])->assertCreated()->assertJsonPath('slug', 'nour');
        $this->assertTrue(User::withoutGlobalScopes()->where('username', 'khaled')->exists());

        // كود المحل واسم المستخدم مش حساسين لحروف كبيرة/صغيرة
        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'NOUR', 'username' => 'KHALED', 'password' => 'qdjfs8466'])->assertOk()
            ->assertJsonPath('user.username', 'khaled')->assertJsonPath('user.tenant.slug', 'nour');

        // نفس اسم المستخدم مسموح في محل تاني، وكل واحد بيدخل محله بس
        $this->fresh();
        $this->createStore($admin, ['name' => 'Other', 'slug' => 'other', 'owner' => ['name' => 'K2', 'username' => 'khaled', 'password' => 'other12345']])->assertCreated();
        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'other', 'username' => 'khaled', 'password' => 'other12345'])->assertOk()->assertJsonPath('user.tenant.slug', 'other');
        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'nour', 'username' => 'khaled', 'password' => 'other12345'])->assertStatus(422);
        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'nope', 'username' => 'khaled', 'password' => 'qdjfs8466'])->assertStatus(422);

        // من غير كود محل = حساب الإدارة بس (صاحب المحل مايدخلش كده)
        $this->fresh();
        $this->postJson('/api/auth/login', ['username' => 'khaled', 'password' => 'qdjfs8466'])->assertStatus(422);

        // اسم مستخدم بمسافات أو عربي مرفوض
        $this->fresh();
        $this->createStore($admin, ['name' => 'Bad', 'slug' => 'bad', 'owner' => ['name' => 'B', 'username' => 'خالد', 'password' => 'secret123']])->assertStatus(422);
    }

    public function test_staff_usernames_are_unique_per_store(): void
    {
        $admin = $this->admin();
        $this->createStore($admin)->assertCreated();
        $owner = User::withoutGlobalScopes()->where('username', 'nour')->first();

        $this->fresh();
        $this->actingAs($owner, 'sanctum')->postJson('/api/users', ['name' => 'Ahmed', 'username' => 'Ahmed', 'password' => 'secret123'])
            ->assertCreated()->assertJsonPath('username', 'ahmed');
        $this->actingAs($owner, 'sanctum')->postJson('/api/users', ['name' => 'Ahmed 2', 'username' => 'ahmed', 'password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('username');
        $this->actingAs($owner, 'sanctum')->postJson('/api/users', ['name' => 'Sp', 'username' => 'ahmed ali', 'password' => 'secret123'])
            ->assertStatus(422);

        $this->fresh();
        $this->postJson('/api/auth/login', ['store' => 'nour-fashion', 'username' => 'ahmed', 'password' => 'secret123'])->assertOk();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** شاشة الدخول: اختيار الموظف من قايمة بدل كتابة اسم المستخدم (للجهاز اللي دخل قبل كده بس) */
class StaffLoginTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(string $slug): Tenant
    {
        $tenant = Tenant::create(['name' => ucfirst($slug), 'slug' => $slug]);
        DefaultRoles::createFor($tenant);
        app(CurrentTenant::class)->runAs($tenant, function () use ($slug) {
            User::forceCreate(['name' => 'Owner', 'username' => 'owner', 'email' => "owner@$slug.test", 'password' => 'password123', 'is_owner' => true]);
            $c = User::forceCreate(['name' => 'Ahmed', 'username' => 'ahmed', 'email' => "ahmed@$slug.test", 'password' => 'password123', 'is_owner' => false]);
            $c->assignRole('كاشير');
            User::forceCreate(['name' => 'Old', 'username' => 'old', 'email' => "old@$slug.test", 'password' => 'password123', 'is_owner' => false, 'is_active' => false]);
            $gone = User::forceCreate(['name' => 'Gone', 'username' => 'gone', 'email' => "gone@$slug.test", 'password' => 'password123', 'is_owner' => false]);
            $gone->delete();
        });

        return $tenant;
    }

    public function test_login_gives_a_device_key_that_lists_only_active_staff_of_that_store(): void
    {
        $this->makeTenant('alpha');
        $this->makeTenant('beta');

        $key = $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'ahmed', 'password' => 'password123'])
            ->assertOk()->json('device_key');
        $this->assertNotEmpty($key);

        $res = $this->postJson('/api/auth/staff', ['store' => 'ALPHA', 'device_key' => $key])->assertOk();
        $this->assertSame(['owner', 'ahmed'], array_column($res->json('data'), 'username')); // المالك الأول، ومن غير الموقوف والمحذوف
        $res->assertJsonPath('data.0.is_owner', true)->assertJsonMissingPath('data.0.id');

        // مفتاح محل تاني أو مفتاح متلعب فيه أو من غير مفتاح: ممنوع
        $this->postJson('/api/auth/staff', ['store' => 'beta', 'device_key' => $key])->assertForbidden();
        $this->postJson('/api/auth/staff', ['store' => 'alpha', 'device_key' => $key . 'x'])->assertForbidden();
        $this->postJson('/api/auth/staff', ['store' => 'alpha'])->assertStatus(422);
        $this->postJson('/api/auth/staff', ['store' => 'nope', 'device_key' => $key])->assertForbidden();

        // الدخول نفسه لسه بالباسوورد
        $this->postJson('/api/auth/login', ['store' => 'alpha', 'username' => 'owner', 'password' => 'wrong'])->assertStatus(422);
    }
}

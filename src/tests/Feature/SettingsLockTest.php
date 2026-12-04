<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/** قفل الإعدادات بكلمة سر خاصة بالمالك، وإدارة المنصة تقدر تتحكم فيها */
class SettingsLockTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    private function lockReq(array $t, string $who, string $method, string $url, array $body = [], ?string $tok = null)
    {
        $this->flushHeaders();
        if ($tok) {
            $this->withHeader('X-Settings-Unlock', $tok);
        }
        $res = $this->actingAs($t[$who], 'sanctum')->json($method, $url, $body);
        $this->flushHeaders();

        return $res;
    }

    public function test_owner_locks_settings_and_changes_need_the_pin(): void
    {
        $t = $this->makeTenant();

        // من غير قفل: زي الأول
        $this->lockReq($t, 'owner', 'get', '/api/settings/lock')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('can_change', false);
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Free'])->assertOk();

        // القفل من إدارة المنصة بس: المالك والمدير مايقدروش يغيّروه
        $this->lockReq($t, 'manager', 'put', '/api/settings/lock', ['pin' => '2468'])->assertForbidden();
        $this->lockReq($t, 'owner', 'put', '/api/settings/lock', ['pin' => '2468'])->assertForbidden();
        $this->platformPin($t, '2468');
        $this->assertStringNotContainsString('2468', (string) Tenant::find($t['tenant']->id)->settings_pin);
        $this->assertStringNotContainsString('settings_pin', $this->lockReq($t, 'owner', 'get', '/api/settings')->getContent());

        // من غير تصريح: مقفول (حتى المالك)
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Hack'])->assertStatus(423)->assertJsonPath('code', 'settings_locked');
        $this->lockReq($t, 'owner', 'post', '/api/settings/receipt-preview', [])->assertStatus(423);
        $this->lockReq($t, 'owner', 'get', '/api/online-settings')->assertStatus(423);
        $this->lockReq($t, 'owner', 'post', '/api/roles', ['name' => 'X', 'permissions' => ['sales.view']])->assertStatus(423);
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Hack'], 'garbage')->assertStatus(423);
        // القراية عادي (الكاشير محتاجها)
        $this->lockReq($t, 'cashier', 'get', '/api/settings')->assertOk()->assertJsonPath('name', 'Free');

        // فتح بكلمة السر
        $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '0000'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $tok2 = $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '2468'])->assertOk()->json('token');
        $this->lockReq($t, 'owner', 'get', '/api/settings/lock', [], $tok2)->assertJsonPath('enabled', true)->assertJsonPath('unlocked', true);
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Samy'], $tok2)->assertOk()->assertJsonPath('name', 'Samy');
        $this->lockReq($t, 'owner', 'post', '/api/roles', ['name' => 'X', 'permissions' => ['sales.view']], $tok2)->assertCreated();

        // التصريح مربوط بالمستخدم، وبيخلص بعد ساعة
        $this->lockReq($t, 'exporter', 'put', '/api/settings', ['name' => 'Other'], $tok2)->assertForbidden();
        Carbon::setTestNow(now()->addMinutes(61));
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Late'], $tok2)->assertStatus(423);
        Carbon::setTestNow();

        // التصريح فيه مدته بالثواني (البرنامج بيحسب الانتهاء بساعته هو، فساعة الجهاز الغلط مابتأثرش)
        $this->assertSame(3600, $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '2468'])->json('expires_in'));
        $this->assertFalse(AuditLog::withoutGlobalScopes()->where('new_values', 'like', '%2468%')->exists());
    }

    public function test_wrong_pin_is_rate_limited(): void
    {
        $t = $this->makeTenant();
        $this->platformPin($t, '2468');
        for ($i = 0; $i < 5; $i++) {
            $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '1111'])->assertStatus(422);
        }
        $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '2468'])->assertStatus(422);
    }

    public function test_platform_admin_sets_and_removes_the_store_settings_pin(): void
    {
        $t = $this->makeTenant();
        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@platform.test', 'password' => 'adminpass1234', 'is_super_admin' => true, 'is_owner' => false, 'is_active' => true]);
        $id = $t['tenant']->id;

        $this->lockReq($t, 'owner', 'post', "/api/admin/tenants/$id/settings-pin", ['pin' => '9999'])->assertForbidden();

        $this->flushHeaders();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/$id/settings-pin", ['pin' => '9090'])->assertOk()->assertJsonPath('settings_locked', true);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/tenants')->assertOk()->assertJsonPath('data.0.settings_locked', true);

        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'X'])->assertStatus(423);
        $tok = $this->lockReq($t, 'owner', 'post', '/api/settings/unlock', ['pin' => '9090'])->assertOk()->json('token');
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'X'], $tok)->assertOk();

        $this->flushHeaders();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/$id/settings-pin", ['pin' => null])->assertOk()->assertJsonPath('settings_locked', false);
        $this->lockReq($t, 'owner', 'put', '/api/settings', ['name' => 'Y'])->assertOk();
        // ومابيظهرش في سجل عمليات المحل
        $this->assertFalse(AuditLog::withoutGlobalScopes()->where('tenant_id', $id)->where('user_id', $admin->id)->exists());
    }

    private function platformPin(array $t, string $pin): void
    {
        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'pin-admin@platform.test', 'password' => 'adminpass1234', 'is_super_admin' => true, 'is_owner' => false, 'is_active' => true]);
        $this->flushHeaders();
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/tenants/' . $t['tenant']->id . '/settings-pin', ['pin' => $pin])->assertOk();
    }
}

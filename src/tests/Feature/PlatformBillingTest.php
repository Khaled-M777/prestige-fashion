<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformBillingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin', 'email' => 'admin@platform.test', 'password' => 'adminpass1234',
            'is_super_admin' => true, 'is_owner' => false, 'is_active' => true,
        ]);
    }

    private function store(User $admin, string $name, string $username, array $extra = []): int
    {
        $body = array_merge([
            'name' => $name, 'price' => 1500, 'billing_months' => 3,
            'subscription_ends_at' => now()->addMonth()->toDateString(),
            'owner' => ['name' => 'O', 'username' => $username, 'password' => 'secret123'],
            'branches' => ['Main'],
        ], $extra);

        return $this->actingAs($admin, 'sanctum')->postJson('/api/admin/tenants', $body)->assertCreated()
            ->assertJsonPath('subscription.price', number_format($body['price'], 2, '.', ''))
            ->assertJsonPath('subscription.billing_months', 3)->json('id');
    }

    public function test_renewal_with_payment_records_period_and_revenue(): void
    {
        $admin = $this->admin();
        $tid = $this->store($admin, 'Nour', 'nour');
        $ends = Tenant::find($tid)->subscription_ends_at->copy();

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/extend", [
            'months' => 3, 'payment' => ['amount' => 1500, 'method' => 'instapay', 'reference' => 'TX-1'],
        ])->assertOk()->assertJsonPath('subscription.ends_at', $ends->copy()->addMonthsNoOverflow(3)->toDateString());

        $p = DB::table('platform_payments')->first();
        $this->assertSame($tid, (int) $p->tenant_id);
        $this->assertEquals(1500, (float) $p->amount);
        $this->assertSame(3, (int) $p->months);
        $this->assertSame($ends->toDateString(), substr((string) $p->period_from, 0, 10));

        // تجديد من غير دفعة مايسجلش فلوس
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/extend", ['months' => 1])->assertOk();
        $this->assertSame(1, DB::table('platform_payments')->count());

        // دفعة ناقصة البيانات بترجع خطأ ومابتمدّش الاشتراك
        $before = Tenant::find($tid)->subscription_ends_at->toDateString();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/extend", ['months' => 1, 'payment' => ['amount' => 100]])->assertStatus(422);
        $this->assertSame($before, Tenant::find($tid)->subscription_ends_at->toDateString());

        // دفعة منفصلة (بدون تجديد)
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/tenants/{$tid}/payments", ['amount' => 250.5, 'method' => 'cash', 'note' => 'تركيب'])->assertCreated();

        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments')->assertOk();
        $this->assertSame(2, $list->json('count'), 'payments: ' . json_encode(DB::table('platform_payments')->get(['id', 'paid_on', 'amount'])) . ' response: ' . json_encode($list->json()));
        $list->assertJsonPath('total', '1750.50')->assertJsonPath('count', 2)->assertJsonPath('by_method.instapay', '1500.00');

        $fin = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/finance')->assertOk();
        $fin->assertJsonPath('this_month', '1750.50')->assertJsonPath('all_time', '1750.50')->assertJsonPath('monthly_recurring', '500.00');
        $this->assertCount(12, $fin->json('months'));
        $this->assertSame('1750.50', $fin->json('months.11.total'));

        $row = collect($this->actingAs($admin, 'sanctum')->getJson('/api/admin/tenants')->json('data'))->firstWhere('id', $tid);
        $this->assertSame('1750.50', $row['payments']['total']);

        // حذف دفعة غلط
        $pid = $list->json('data.0.id');
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/payments/{$pid}")->assertOk();
        $this->assertSame(1, DB::table('platform_payments')->count());
    }

    public function test_due_list_shows_expiring_and_expired_with_expected_amount(): void
    {
        $admin = $this->admin();
        $a = $this->store($admin, 'Expiring', 'own1', ['subscription_ends_at' => now()->addDays(3)->toDateString()]);
        $b = $this->store($admin, 'Grace', 'own2', ['subscription_ends_at' => now()->subDays(2)->toDateString(), 'price' => 900]);
        $this->store($admin, 'Fine', 'own3', ['subscription_ends_at' => now()->addMonths(5)->toDateString()]);
        $d = $this->store($admin, 'Stopped', 'own4', ['subscription_ends_at' => now()->subDays(30)->toDateString()]);
        Tenant::find($d)->update(['status' => 'suspended']);

        $fin = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/finance')->assertOk();
        $this->assertSame([$b, $a], collect($fin->json('due'))->pluck('id')->all());
        $fin->assertJsonPath('due_expected', '2400.00');
    }

    public function test_store_accounts_cannot_see_platform_money(): void
    {
        $admin = $this->admin();
        $this->store($admin, 'Nour', 'nour');
        $owner = User::withoutGlobalScopes()->where('username', 'nour')->first();

        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'sanctum')->getJson('/api/admin/finance')->assertForbidden();
        $this->actingAs($owner, 'sanctum')->getJson('/api/admin/payments')->assertForbidden();
    }
}

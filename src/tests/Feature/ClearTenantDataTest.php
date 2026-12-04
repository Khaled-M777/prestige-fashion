<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class ClearTenantDataTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_clears_operational_data_of_one_tenant_only_and_keeps_setup(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');

        // فاتورة بيع في المحل الأول
        $this->actingAs($a['cashier'], 'sanctum')->postJson('/api/shifts/open', ['branch_id' => $a['a'], 'opening_cash' => 0])->assertCreated();
        $this->actingAs($a['cashier'], 'sanctum')->postJson('/api/sales', [
            'items' => [['variant_id' => $a['v1'], 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 100]],
        ])->assertCreated();

        $this->artisan('tenant:clear-data', ['slug' => 'alpha', '--force' => true])->assertSuccessful();

        $ta = $a['tenant']->id;
        foreach (['products', 'product_variants', 'sales', 'sale_items', 'stock_levels', 'stock_movements', 'shifts', 'counters', 'audit_logs'] as $t) {
            $this->assertSame(0, DB::table($t)->where('tenant_id', $ta)->count(), $t);
        }
        // الإعدادات والفروع والموظفين فاضلين
        $this->assertSame(2, Branch::withoutGlobalScopes()->where('tenant_id', $ta)->count());
        $this->assertSame(4, User::withoutGlobalScopes()->where('tenant_id', $ta)->count());
        $this->assertSame(1, DB::table('categories')->where('tenant_id', $ta)->count());

        // المحل التاني محدش لمسه
        $this->assertSame(1, DB::table('products')->where('tenant_id', $b['tenant']->id)->count());
        $this->assertGreaterThan(0, DB::table('stock_levels')->where('tenant_id', $b['tenant']->id)->count());

        // المنتج الجديد بعد التصفير بيبدأ من الأول
        $this->assertSame('P0001', $this->actingAs($a['owner'], 'sanctum')->postJson('/api/products', ['name' => 'New', 'sale_price' => 10])->json('code'));
    }

    public function test_requires_typing_the_slug_to_confirm(): void
    {
        $a = $this->makeTenant('alpha');
        $this->artisan('tenant:clear-data', ['slug' => 'alpha'])
            ->expectsQuestion("⚠ ده هيمسح الداتا دي نهائياً من محل «Alpha». للتأكيد اكتب كود المحل (alpha)", 'no')
            ->assertFailed();
        $this->assertSame(1, DB::table('products')->where('tenant_id', $a['tenant']->id)->count());
    }
}

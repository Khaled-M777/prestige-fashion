<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class PosStockTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_cashier_gets_all_levels_of_his_shift_branch_only(): void
    {
        $t = $this->makeTenant('alpha');
        $other = $this->makeTenant('beta');

        $this->req($t, 'cashier', 'get', '/api/pos/stock')->assertStatus(422);

        $this->open($t, 'cashier', $t['a']);
        $res = $this->req($t, 'cashier', 'get', '/api/pos/stock')->assertOk();

        $res->assertJsonPath('branch_id', $t['a'])->assertJsonPath('allow_negative', false);
        $levels = $res->json('levels');
        $this->assertEquals([(string) $t['v1'] => 20, (string) $t['v2'] => 2], $levels);
        $this->assertArrayNotHasKey((string) $other['v1'], $levels);

        // بعد البيع الرصيد بيقل، والصنف اللي خلص بيختفي (يعني صفر)
        $this->sell($t, 'cashier', [['variant_id' => $t['v2'], 'quantity' => 2]], 200)->assertCreated();
        $levels = $this->req($t, 'cashier', 'get', '/api/pos/stock')->assertOk()->json('levels');
        $this->assertEquals([(string) $t['v1'] => 20], $levels);
    }

    public function test_same_client_uuid_twice_creates_one_sale(): void
    {
        $t = $this->makeTenant('alpha');
        $this->open($t, 'cashier', $t['a']);

        $first = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['client_uuid' => 'abc-1'])->assertCreated();
        $again = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['client_uuid' => 'abc-1'])->assertOk();

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(19, $this->qty('branch', $t['a'], $t['v1']));
    }

    public function test_cannot_sell_on_a_shift_closed_by_the_manager(): void
    {
        $t = $this->makeTenant('alpha');
        $shift = $this->open($t, 'cashier', $t['a'])->json('id');

        $this->req($t, 'manager', 'post', "/api/shifts/{$shift}/close", ['closing_cash' => 0])->assertOk();

        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertStatus(422);
        $this->assertSame(20, $this->qty('branch', $t['a'], $t['v1']));
    }
}

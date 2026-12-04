<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(string $slug): Tenant
    {
        return Tenant::create(['name' => ucfirst($slug), 'slug' => $slug]);
    }

    public function test_tenant_only_sees_its_own_branches(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');
        $ctx = app(CurrentTenant::class);

        $ctx->runAs($a, fn () => Branch::create(['name' => 'A1', 'code' => 'B1']));
        $ctx->runAs($b, fn () => Branch::create(['name' => 'B1', 'code' => 'B1']));

        $this->assertSame(['A1'], $ctx->runAs($a, fn () => Branch::pluck('name')->all()));
        $this->assertSame(['B1'], $ctx->runAs($b, fn () => Branch::pluck('name')->all()));
    }

    public function test_new_records_get_the_current_tenant_id_automatically(): void
    {
        $a = $this->makeTenant('alpha');

        $branch = app(CurrentTenant::class)->runAs($a, fn () => Branch::create(['name' => 'X', 'code' => 'X1']));

        $this->assertSame($a->id, $branch->tenant_id);
    }

    public function test_branch_code_can_repeat_across_tenants_but_not_inside_one(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');
        $ctx = app(CurrentTenant::class);

        $ctx->runAs($a, fn () => Branch::create(['name' => 'One', 'code' => 'BR1']));
        $ctx->runAs($b, fn () => Branch::create(['name' => 'One', 'code' => 'BR1'])); // مسموح

        $this->expectException(\Illuminate\Database\QueryException::class);
        $ctx->runAs($a, fn () => Branch::create(['name' => 'Dup', 'code' => 'BR1'])); // ممنوع
    }

    public function test_users_are_isolated_and_tenant_id_is_not_mass_assignable(): void
    {
        $a = $this->makeTenant('alpha');
        $b = $this->makeTenant('beta');
        $ctx = app(CurrentTenant::class);

        $ctx->runAs($a, fn () => User::forceCreate(['name' => 'U1', 'email' => 'u1@a.test', 'password' => 'secret123']));
        $ctx->runAs($b, fn () => User::forceCreate(['name' => 'U2', 'email' => 'u2@b.test', 'password' => 'secret123']));

        $this->assertSame(['u1@a.test'], $ctx->runAs($a, fn () => User::pluck('email')->all()));

        // محاولة تمرير tenant_id من برا مش بتتحفظ
        $user = $ctx->runAs($a, fn () => User::create([
            'name' => 'Sneaky', 'email' => 's@a.test', 'password' => 'secret123', 'tenant_id' => $b->id,
        ]));
        $this->assertSame($a->id, $user->tenant_id);
    }
}

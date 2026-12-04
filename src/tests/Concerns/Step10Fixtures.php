<?php

namespace Tests\Concerns;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Color;
use App\Models\Size;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

trait Step10Fixtures
{
    /**
     * سعر 100 وتكلفة 40. منتج T1 بمتغيرين (M-Black=v1, M-White=v2). فرع A: v1=20, v2=2. مفيش رصيد في B ولا المخزن.
     * manager و cashier على فرع A. exporter: تصدير + كل الفروع بدون صلاحيات مالية.
     */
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

            Role::findOrCreate('Exporter', 'web')->syncPermissions(['reports.view', 'reports.export', 'sales.view', 'sales.view_all_branches', 'products.view', 'inventory.view']);
            $exporter = $mk('exporter', 'Exporter');

            $w = Warehouse::create(['name' => 'WH', 'code' => 'W1', 'is_main' => true]);
            $a = Branch::create(['name' => 'Branch A', 'code' => 'A']);
            $b = Branch::create(['name' => 'Branch B', 'code' => 'B']);
            $manager->branches()->attach($a->id);
            $cashier->branches()->attach($a->id);

            $s = Size::create(['name' => 'M', 'code' => 'M', 'sort_order' => 1]);
            $c1 = Color::create(['name' => 'Black', 'code' => 'BLK']);
            $c2 = Color::create(['name' => 'White', 'code' => 'WHT']);
            $cat = Category::create(['name' => 'Tees']);

            $o = $owner->fresh();
            $res = $this->actingAs($o, 'sanctum')->postJson('/api/products', [
                'name' => 'Tee', 'code' => 'T1', 'category_id' => $cat->id, 'sale_price' => 100, 'cost_price' => 40,
                'size_ids' => [$s->id], 'color_ids' => [$c1->id, $c2->id],
            ])->assertCreated();
            // كود قديم من قبل ما السيستم يعمل الأكواد لوحده (زي اللي بييجي من ملف استيراد)
            DB::table('products')->where('id', $res->json('id'))->update(['code' => 'T1']);
            $v1 = $res->json('variants.0.id');
            $v2 = $res->json('variants.1.id');

            $this->actingAs($o, 'sanctum')->postJson('/api/inventory/receive', [
                'location' => ['type' => 'branch', 'id' => $a->id],
                'items' => [['variant_id' => $v1, 'quantity' => 20], ['variant_id' => $v2, 'quantity' => 2]],
            ])->assertCreated();

            return [
                'tenant' => $tenant, 'owner' => $o, 'manager' => $manager->fresh(), 'cashier' => $cashier->fresh(), 'exporter' => $exporter->fresh(),
                'a' => $a->id, 'b' => $b->id, 'w' => $w->id, 'v1' => $v1, 'v2' => $v2, 'cat' => $cat->id,
            ];
        });
    }

    private function req(array $t, string $who, string $method, string $url, array $body = [])
    {
        return $this->actingAs($t[$who], 'sanctum')->json($method, $url, $body);
    }

    private function open(array $t, string $who, int $branch, float $cash = 0)
    {
        return $this->req($t, $who, 'post', '/api/shifts/open', ['branch_id' => $branch, 'opening_cash' => $cash])->assertSuccessful(); // أول واحد بيفتح، والباقي بيدخلوا على نفس وردية الفرع
    }

    private function sell(array $t, string $who, array $lines, float $pay, array $extra = [])
    {
        return $this->req($t, $who, 'post', '/api/sales', array_merge([
            'items' => $lines, 'payments' => [['method' => 'cash', 'amount' => $pay]],
        ], $extra));
    }

    private function qty(string $type, int $loc, int $variant): int
    {
        return (int) DB::table('stock_levels')->where(['location_type' => $type, 'location_id' => $loc, 'variant_id' => $variant])->value('quantity');
    }
}

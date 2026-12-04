<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use Illuminate\Database\Seeder;

/**
 * بيانات تجريبية للتطوير فقط: عميل واحد بـ 3 فروع ومخزن رئيسي وأونر
 * ومدير فرع وكاشير. كلمة السر للكل: password (تتغير قبل أي نشر حقيقي).
 */
class DemoTenantSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'samy'],
            ['name' => 'Samy', 'currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'locale' => 'ar']
        );

        DefaultRoles::createFor($tenant);

        app(CurrentTenant::class)->runAs($tenant, function () {
            $branches = collect([
                ['code' => 'BR1', 'name' => 'الفرع الأول'],
                ['code' => 'BR2', 'name' => 'الفرع الثاني'],
                ['code' => 'BR3', 'name' => 'الفرع الثالث'],
            ])->map(fn ($b) => Branch::firstOrCreate(['code' => $b['code']], $b));

            $warehouse = Warehouse::firstOrCreate(
                ['code' => 'WH1'],
                ['name' => 'المخزن الرئيسي', 'is_main' => true]
            );

            $owner = $this->user('owner@samy.test', 'Owner', isOwner: true);
            $owner->branches()->syncWithoutDetaching($branches->pluck('id'));
            $owner->warehouses()->syncWithoutDetaching([$warehouse->id]);

            $manager = $this->user('manager@samy.test', 'Branch Manager');
            $manager->syncRoles(['مدير فرع']);
            $manager->branches()->syncWithoutDetaching([$branches[0]->id]);

            $cashier = $this->user('cashier@samy.test', 'Cashier');
            $cashier->syncRoles(['كاشير']);
            $cashier->branches()->syncWithoutDetaching([$branches[0]->id]);
        });
    }

    private function user(string $email, string $name, bool $isOwner = false): User
    {
        // الدخول بكود المحل (samy) + اسم المستخدم (owner / manager / cashier)
        $username = explode('@', $email)[0];

        return User::where('username', $username)->first()
            ?? User::forceCreate([
                'username' => $username,
                'name' => $name,
                'password' => 'password',
                'is_owner' => $isOwner,
                'is_active' => true,
            ]);
    }
}

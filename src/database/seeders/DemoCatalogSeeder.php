<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Color;
use App\Models\Size;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Illuminate\Database\Seeder;

/** مقاسات وألوان وأقسام جاهزة للعميل التجريبي (للتطوير فقط) */
class DemoCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('slug', 'samy')->first();
        if (! $tenant) {
            return;
        }

        app(CurrentTenant::class)->runAs($tenant, function () {
            foreach ([['S', 1], ['M', 2], ['L', 3], ['XL', 4], ['XXL', 5]] as [$code, $order]) {
                Size::firstOrCreate(['code' => $code], ['name' => $code, 'sort_order' => $order]);
            }

            foreach ([['BLK', 'أسود', '#111111'], ['WHT', 'أبيض', '#FFFFFF'], ['NVY', 'كحلي', '#1F2A44'], ['BEG', 'بيج', '#D8C3A5']] as [$code, $name, $hex]) {
                Color::firstOrCreate(['code' => $code], ['name' => $name, 'hex' => $hex]);
            }

            foreach (['تيشرتات', 'قمصان', 'بناطيل', 'جاكيتات'] as $name) {
                Category::firstOrCreate(['name' => $name]);
            }
        });
    }
}

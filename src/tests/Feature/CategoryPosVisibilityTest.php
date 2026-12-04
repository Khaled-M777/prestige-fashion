<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class CategoryPosVisibilityTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_hidden_category_is_removed_from_pos_grid_but_still_searchable(): void
    {
        $t = $this->makeTenant();
        $owner = $this->actingAs($t['owner'], 'sanctum');

        $this->assertCount(1, $owner->getJson('/api/products?active=1&pos=1')->json('data'));

        $owner->putJson("/api/lookups/categories/{$t['cat']}", ['show_in_pos' => false])->assertOk()->assertJsonPath('show_in_pos', false);

        // من الكروت: اختفى
        $this->assertCount(0, $owner->getJson('/api/products?active=1&pos=1')->json('data'));
        // بالبحث وباقي الشاشات: موجود
        $this->assertCount(1, $owner->getJson('/api/products?active=1&pos=1&search=Tee')->json('data'));
        $this->assertCount(1, $owner->getJson('/api/products?active=1')->json('data'));
        // والكاشير لسه يقدر يبيعه بالباركود
        $barcode = \App\Models\ProductVariant::withoutGlobalScopes()->find($t['v1'])->barcode;
        $this->assertCount(1, $this->actingAs($t['cashier'], 'sanctum')->getJson('/api/variants/search?q=' . $barcode)->json('data'));
    }
}

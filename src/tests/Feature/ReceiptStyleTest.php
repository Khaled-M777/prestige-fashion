<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/** شكل الإيصال: اللوجو وأحجام الخط والمعاينة */
class ReceiptStyleTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    // صورة PNG صغيرة 1×1
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function test_logo_and_sizes_are_saved_and_printed_on_the_receipt(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'get', '/api/settings')->assertOk()
            ->assertJsonPath('settings.receipt.font_size', 12)->assertJsonPath('settings.receipt.logo', null);

        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['receipt' => [
            'logo' => self::PNG, 'logo_width' => 45, 'show_name' => false, 'font_size' => 14, 'title_size' => 22, 'total_size' => 20, 'bold' => true,
        ]]])->assertOk()->assertJsonPath('settings.receipt.logo', self::PNG)->assertJsonPath('settings.receipt.font_size', 14);

        // سجل العمليات مايشيلش الصورة نفسها
        $log = AuditLog::where('event', 'settings_updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('iVBORw0KGgo', json_encode($log->new));

        $this->open($t, 'owner', $t['a']);
        $id = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated()->json('id');
        $html = $this->actingAs($t['owner'], 'sanctum')->get("/api/sales/$id/receipt?format=html")->assertOk()->getContent();
        $this->assertStringContainsString('<img src="' . self::PNG . '"', $html);
        $this->assertStringContainsString('width:45%', $html);
        $this->assertStringContainsString('font:14px', $html);
        $this->assertStringContainsString('font-weight:bold', $html);
        $this->assertStringContainsString('class="total" style="font-size:20px"', $html);
        $this->assertStringNotContainsString('font-size:22px', $html); // اسم المحل مخفي لأن فيه لوجو

        // عرض منطقة الطباعة والتحريك
        $this->assertStringContainsString('width:72mm;margin:0 0 0 4mm', $html); // تلقائي: 72مم في نص ورق 80
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['receipt' => ['print_width' => 70, 'offset' => 3]]])->assertOk();
        $html = $this->actingAs($t['owner'], 'sanctum')->get("/api/sales/$id/receipt?format=html")->getContent();
        $this->assertStringContainsString('width:70mm;margin:0 0 0 8mm', $html);

        // شيل اللوجو: اسم المحل يرجع
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['receipt' => ['logo' => null]]])->assertOk()->assertJsonPath('settings.receipt.logo', null);
        $html = $this->actingAs($t['owner'], 'sanctum')->get("/api/sales/$id/receipt?format=html")->getContent();
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('font-size:22px', $html);
    }

    public function test_bad_values_are_rejected(): void
    {
        $t = $this->makeTenant();
        $bad = fn ($receipt) => $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['receipt' => $receipt]])->assertStatus(422);
        $bad(['logo' => 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=']);
        $bad(['logo' => 'javascript:alert(1)']);
        $bad(['logo' => 'data:image/png;base64,' . base64_encode(str_repeat('x', 210 * 1024))]);
        $bad(['font_size' => 40]);
        $bad(['logo_width' => 5]);
        $bad(['title_size' => 'big']);
        $bad(['offset' => 40]);
        $bad(['print_width' => 100]);
    }

    public function test_preview_uses_unsaved_values_and_needs_permission(): void
    {
        $t = $this->makeTenant();
        $res = $this->actingAs($t['owner'], 'sanctum')->post('/api/settings/receipt-preview', [
            'name' => 'Preview Store',
            'settings' => ['receipt' => ['header' => ['سطر تجربة'], 'logo' => self::PNG, 'show_name' => true, 'title_size' => 26, 'paper_width_mm' => 58]],
        ])->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('Preview Store', $html);
        $this->assertStringContainsString('سطر تجربة', $html);
        $this->assertStringContainsString('font-size:26px', $html);
        $this->assertStringContainsString('size:58mm', $html);
        // المعاينة مابتحفظش حاجة
        $this->req($t, 'owner', 'get', '/api/settings')->assertJsonPath('settings.receipt.logo', null)->assertJsonPath('settings.receipt.paper_width_mm', 80);

        $this->actingAs($t['cashier'], 'sanctum')->postJson('/api/settings/receipt-preview', [])->assertForbidden();
    }
}

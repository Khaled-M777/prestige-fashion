<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

class SettingsReceiptTest extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_any_user_reads_settings_but_only_permitted_users_change_them(): void
    {
        $t = $this->makeTenant();

        $res = $this->req($t, 'cashier', 'get', '/api/settings')->assertOk();
        $res->assertJsonPath('name', 'Alpha')->assertJsonPath('currency', 'EGP')->assertJsonPath('timezone', 'Africa/Cairo')
            ->assertJsonPath('settings.allow_negative_stock', false)->assertJsonPath('settings.receipt.paper_width_mm', 80)
            ->assertJsonPath('settings.low_stock_threshold', 3);

        $this->req($t, 'cashier', 'put', '/api/settings', ['name' => 'Hack'])->assertForbidden();
        $this->req($t, 'manager', 'put', '/api/settings', ['name' => 'Hack'])->assertForbidden();

        $this->req($t, 'owner', 'put', '/api/settings', [
            'name' => 'Samy', 'settings' => [
                'store_phone' => '0100', 'tax_number' => '123', 'low_stock_threshold' => 5,
                'receipt' => ['header' => ['Welcome', 'Cairo', 'Mall'], 'footer' => 'Thanks', 'paper_width_mm' => 58],
            ],
        ])->assertOk()->assertJsonPath('name', 'Samy')->assertJsonPath('settings.receipt.header.2', 'Mall')
            ->assertJsonPath('settings.receipt.paper_width_mm', 58)->assertJsonPath('settings.receipt.show_barcode', true);

        // الهيدر بيتبدل مش بيتدمج
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['receipt' => ['header' => ['Only']]]])->assertOk()
            ->assertJsonCount(1, 'settings.receipt.header')->assertJsonPath('settings.receipt.footer', 'Thanks');

        // الكاشير يشوف التغيير
        $this->req($t, 'cashier', 'get', '/api/settings')->assertJsonPath('name', 'Samy')->assertJsonPath('settings.store_phone', '0100');

        $log = AuditLog::withoutGlobalScopes()->where('event', 'settings_updated')->first();
        $this->assertNotNull($log);
    }

    public function test_settings_validation(): void
    {
        $t = $this->makeTenant();
        $bad = fn (array $b) => $this->req($t, 'owner', 'put', '/api/settings', $b)->assertStatus(422);

        $bad(['currency' => 'egp']);
        $bad(['timezone' => 'Mars/Base']);
        $bad(['locale' => 'fr']);
        $bad(['settings' => ['receipt' => ['paper_width_mm' => 70]]]);
        $bad(['settings' => ['receipt' => ['header' => ['a', 'b', 'c', 'd', 'e', 'f']]]]);
        $bad(['settings' => ['low_stock_threshold' => -1]]);
        $bad(['settings' => ['allow_negative_stock' => 'maybe']]);
    }

    public function test_currency_is_locked_after_the_first_sale(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'put', '/api/settings', ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'USD');
        $this->req($t, 'owner', 'put', '/api/settings', ['currency' => 'EGP'])->assertOk();

        $this->open($t, 'owner', $t['a']);
        $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();
        $this->req($t, 'owner', 'put', '/api/settings', ['currency' => 'USD'])->assertStatus(422);
        $this->req($t, 'owner', 'put', '/api/settings', ['currency' => 'EGP', 'name' => 'Renamed'])->assertOk();
    }

    public function test_negative_stock_setting_controls_selling_beyond_stock(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'owner', $t['a']);
        $line = [['variant_id' => $t['v2'], 'quantity' => 3]];      // الرصيد 2

        $this->sell($t, 'owner', $line, 300)->assertStatus(422);
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['allow_negative_stock' => true]])->assertOk();
        $this->sell($t, 'owner', $line, 300)->assertCreated();
        $this->assertSame(-1, $this->qty('branch', $t['a'], $t['v2']));
    }

    public function test_receipt_json_has_everything_the_printer_needs(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => [
            'store_phone' => '0100', 'receipt' => ['header' => ['Welcome'], 'footer' => 'Thanks'],
        ]])->assertOk();

        $this->open($t, 'cashier', $t['a']);
        $sale = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 2]], 300)->assertCreated();
        $id = $sale->json('id');

        $r = $this->req($t, 'cashier', 'get', "/api/sales/$id/receipt")->assertOk();
        $r->assertJsonPath('store.name', 'Alpha')->assertJsonPath('store.phone', '0100')->assertJsonPath('store.currency', 'EGP')
            ->assertJsonPath('header.0', 'Welcome')->assertJsonPath('footer', 'Thanks')
            ->assertJsonPath('branch.name', 'Branch A')->assertJsonPath('sale.cashier', 'Cashier')
            ->assertJsonPath('items.0.name', 'Tee')->assertJsonPath('items.0.attributes', 'M Black')
            ->assertJsonPath('items.0.quantity', 2)->assertJsonPath('items.0.unit_price', '100.00')->assertJsonPath('items.0.line_total', '200.00')
            ->assertJsonPath('totals.total', '200.00')->assertJsonPath('totals.paid', '300.00')->assertJsonPath('totals.change', '100.00')
            ->assertJsonPath('payments.0.method', 'cash')->assertJsonPath('returned_total', '0.00');
        $this->assertSame($sale->json('number'), $r->json('sale.number'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $r->json('sale.date'));
        $this->assertArrayNotHasKey('barcode_value', $r->json());
    }

    public function test_receipt_respects_branch_access_and_tenants(): void
    {
        $t = $this->makeTenant('alpha');
        $u = $this->makeTenant('beta');

        // بيع في فرع B بواسطة المالك (الكاشير والمدير على A فقط)
        $this->open($t, 'owner', $t['b']);
        $this->req($t, 'owner', 'post', '/api/inventory/receive', ['location' => ['type' => 'branch', 'id' => $t['b']], 'items' => [['variant_id' => $t['v1'], 'quantity' => 5]]])->assertCreated();
        $sale = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();
        $id = $sale->json('id');

        $this->req($t, 'cashier', 'get', "/api/sales/$id/receipt")->assertForbidden();
        $this->req($t, 'owner', 'get', "/api/sales/$id/receipt")->assertOk();
        $this->req($u, 'owner', 'get', "/api/sales/$id/receipt")->assertNotFound();
        $this->req($t, 'owner', 'get', '/api/sales/999999/receipt')->assertNotFound();
    }

    public function test_receipt_html_is_escaped_sized_and_marks_voided_sales(): void
    {
        $t = $this->makeTenant();
        $this->req($t, 'owner', 'put', '/api/settings', ['name' => 'A&B <script>x</script>', 'settings' => ['receipt' => ['paper_width_mm' => 58]]])->assertOk();

        $this->open($t, 'owner', $t['a']);
        $sale = $this->sell($t, 'owner', [['variant_id' => $t['v1'], 'quantity' => 1, 'discount' => 10]], 90)->assertCreated();
        $id = $sale->json('id');

        $res = $this->actingAs($t['owner'], 'sanctum')->get("/api/sales/$id/receipt?format=html")->assertOk();
        $this->assertStringContainsString('text/html', $res->headers->get('Content-Type'));
        $html = $res->getContent();
        $this->assertStringContainsString('A&amp;B &lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('size:58mm', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString($sale->json('number'), $html);
        $this->assertStringNotContainsString('فاتورة ملغاة', $html);

        $this->req($t, 'owner', 'post', "/api/sales/$id/void", ['reason' => 'x'])->assertOk();
        $this->assertStringContainsString('فاتورة ملغاة', $this->actingAs($t['owner'], 'sanctum')->get("/api/sales/$id/receipt?format=html")->getContent());
    }
}

<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\Step10Fixtures;
use Tests\TestCase;

/** تحديث 37: بحث الفواتير بالعميل وبتوقيت المحل، الاستبدال على نفس الفاتورة، وردية واحدة للفرع، فصل العملاء، الموظفين */
class Step37Test extends TestCase
{
    use RefreshDatabase, Step10Fixtures;

    public function test_invoice_search_by_customer_and_dates_in_store_timezone(): void
    {
        $t = $this->makeTenant();
        $this->open($t, 'cashier', $t['a']);
        $a = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['customer' => ['name' => 'Mona Ali', 'phone' => '01012345678']])->assertCreated();
        $b = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();

        $this->assertSame([$a->json('id')], collect($this->req($t, 'owner', 'get', '/api/sales?customer=mona')->json('data'))->pluck('id')->all());
        $this->assertSame([$a->json('id')], collect($this->req($t, 'owner', 'get', '/api/sales?customer=2345')->json('data'))->pluck('id')->all());

        // فاتورة الساعة 1 بالليل بتوقيت القاهرة (23:00 UTC امبارح) لازم تتحسب على يومها بتوقيت مصر
        Sale::withoutGlobalScopes()->whereKey($b->json('id'))->update(['created_at' => Carbon::parse('2026-11-05 23:00:00', 'UTC')]);
        $this->assertSame([$b->json('id')], collect($this->req($t, 'owner', 'get', '/api/sales?from=2026-11-06&to=2026-11-06')->json('data'))->pluck('id')->all());
        $this->assertSame([], $this->req($t, 'owner', 'get', '/api/sales?from=2026-11-05&to=2026-11-05')->json('data'));

        // الإيصال فيه اسم العميل ورقمه
        $html = $this->req($t, 'owner', 'get', '/api/sales/' . $a->json('id') . '/receipt?format=html')->getContent();
        $this->assertStringContainsString('Mona Ali', $html);
        $this->assertStringContainsString('تليفون العميل', $html);
    }

    public function test_one_shared_shift_per_branch_and_owner_switches_branches_freely(): void
    {
        $t = $this->makeTenant();
        $a = $this->req($t, 'cashier', 'post', '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 50])->assertCreated()->json('id');
        // المدير بيدخل على نفس الوردية (من غير رصيد افتتاحي جديد)
        $this->req($t, 'manager', 'post', '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 999])->assertOk()->assertJsonPath('id', $a);
        $this->assertEquals(50, $this->req($t, 'manager', 'get', '/api/shifts/current')->json('shift.opening_cash'));
        $this->sell($t, 'manager', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated()->assertJsonPath('shift_id', $a);

        // المالك يفتح وردية فرع B ويرجع لفرع A بالهيدر من غير ما يقفل حاجة
        $b = $this->req($t, 'owner', 'post', '/api/shifts/open', ['branch_id' => $t['b'], 'opening_cash' => 0])->assertCreated()->json('id');
        $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['a'])->getJson('/api/shifts/current')->assertJsonPath('shift.id', $a);
        $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['b'])->getJson('/api/shifts/current')->assertJsonPath('shift.id', $b);
        // الكاشير مايقدرش يختار فرع مش بتاعه بالهيدر
        $this->actingAs($t['cashier'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['b'])->getJson('/api/shifts/current')->assertJsonPath('shift.id', $a);
        $this->actingAs($t['cashier'], 'sanctum')->getJson('/api/shifts/current?branch_id=' . $t['b'])->assertForbidden();
    }

    public function test_customers_per_branch_option_and_branch_receipt(): void
    {
        $t = $this->makeTenant();
        // مقفول (الافتراضي): العملاء مشتركين
        $this->open($t, 'cashier', $t['a']);
        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['customer' => ['name' => 'Old', 'phone' => '01000000001']])->assertCreated();

        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['customers_per_branch' => true]])->assertOk();
        // العميل القديم اتربط بفرع أول فاتورة ليه
        $this->assertSame($t['a'], (int) DB::table('customers')->where('phone', '01000000001')->value('branch_id'));

        // عميل جديد في فرع A
        $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100, ['customer' => ['name' => 'Mona', 'phone' => '01011111111']])->assertCreated();
        $this->assertCount(2, $this->req($t, 'cashier', 'get', '/api/pos/customers')->json('data'));
        // من فرع B مايظهروش
        $this->assertCount(0, $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['b'])->getJson('/api/customers')->json('data'));
        $this->assertCount(2, $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['a'])->getJson('/api/customers')->json('data'));
        // نفس الرقم ينفع يتسجّل في فرع B كعميل منفصل
        $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $t['b'])->postJson('/api/customers', ['name' => 'Mona B', 'phone' => '01011111111'])->assertCreated();
        $this->assertSame(2, DB::table('customers')->where('phone', '01011111111')->count());

        // إيصال باسم ولوجو الفرع
        $this->req($t, 'owner', 'put', '/api/branches/' . $t['a'], ['receipt_name' => 'Samy Maadi', 'receipt_footer' => 'الاستبدال خلال 14 يوم'])->assertOk();
        $sale = $this->sell($t, 'cashier', [['variant_id' => $t['v1'], 'quantity' => 1]], 100)->assertCreated();
        $html = $this->req($t, 'owner', 'get', '/api/sales/' . $sale->json('id') . '/receipt?format=html')->getContent();
        $this->assertStringContainsString('Samy Maadi', $html);
        $this->assertStringContainsString('الاستبدال خلال 14 يوم', $html);
    }

    public function test_employees_payroll_expense_option_and_attendance(): void
    {
        $t = $this->makeTenant();
        // الاسم والتليفون إجباري
        $this->req($t, 'owner', 'post', '/api/employees', ['name' => 'Ali'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $id = $this->req($t, 'owner', 'post', '/api/employees', ['name' => 'Ali', 'phone' => '0100 000 0002', 'branch_id' => $t['a'], 'salary' => 5000])->assertCreated()->json('id');

        $m = now('Africa/Cairo')->format('Y-m');
        // من غير إعداد المصروف: السلفة مابتتسجلش مصروف
        $this->req($t, 'owner', 'post', "/api/employees/$id/payroll", ['type' => 'advance', 'amount' => 500])->assertCreated()->assertJsonPath('as_expense', false);
        $this->req($t, 'owner', 'post', "/api/employees/$id/payroll", ['type' => 'bonus', 'amount' => 300])->assertCreated();
        $this->req($t, 'owner', 'post', "/api/employees/$id/payroll", ['type' => 'deduction', 'amount' => 200])->assertCreated();
        $this->assertSame(0, DB::table('expenses')->count());

        // مع الإعداد: المرتب بيتسجّل مصروف، والصرف من الدرج بيقلّل نقدية الوردية
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['employees' => ['payroll_expense' => true, 'attendance' => true]]])->assertOk();
        $this->open($t, 'cashier', $t['a'], 3000);
        $this->req($t, 'owner', 'post', "/api/employees/$id/payroll", ['type' => 'salary', 'amount' => 2000, 'from_drawer' => true])->assertCreated()->assertJsonPath('as_expense', true)->assertJsonPath('from_drawer', true);
        $this->assertSame(1, DB::table('expenses')->count());
        $this->assertEquals(1000, $this->req($t, 'cashier', 'get', '/api/shifts/current')->json('shift.expected_cash_now'));

        // المستحق: 5000 + 300 − 200 − 500 سلفة − 2000 اتصرف = 2600
        $e = $this->req($t, 'owner', 'get', "/api/employees/$id?month=$m")->assertOk();
        $this->assertEquals(2600, $e->json('summary.remaining'));
        $this->assertCount(4, $e->json('entries'));

        // الحضور (المدير عنده صلاحية الحضور)
        $this->req($t, 'owner', 'post', '/api/attendance', ['employee_id' => $id, 'action' => 'in'])->assertOk()->assertJsonPath('record.status', 'present');
        $this->req($t, 'owner', 'post', '/api/attendance', ['employee_id' => $id, 'action' => 'out'])->assertOk();
        $this->assertNotNull($this->req($t, 'owner', 'get', '/api/attendance')->json('data.0.record.check_out'));

        // الكاشير مايشوفش المرتبات
        $this->req($t, 'cashier', 'get', '/api/employees')->assertForbidden();
        // حذف المرتب بيشيل المصروف كمان
        $salary = collect($e->json('entries'))->firstWhere('type', 'salary')['id'];
        $this->req($t, 'owner', 'delete', "/api/payroll/$salary")->assertOk();
        $this->assertSame(0, DB::table('expenses')->whereNull('deleted_at')->count());
    }

    public function test_offline_snapshot_and_idempotent_replay_with_original_time(): void
    {
        $t = $this->makeTenant();
        $snap = $this->req($t, 'cashier', 'get', '/api/offline/snapshot')->assertOk();
        $this->assertSame($t['a'], $snap->json('branch_id'));
        $this->assertNotEmpty($snap->json('products'));
        $this->assertStringContainsString('.total', $snap->json('receipt.css'));

        $op = fn (string $uuid, string $at, string $path, array $body, ?string $ref = null) => $this->actingAs($t['cashier'], 'sanctum')
            ->withHeaders(array_filter(['X-Offline-Op' => $uuid, 'X-Offline-At' => $at, 'X-Offline-Ref' => $ref]))->postJson($path, $body);

        // وردية وفاتورة اتعملوا أوفلاين امبارح، والفاتورة بتبيع أكتر من الرصيد (2 في v2 وبنبيع 3)
        $at = now()->subDay()->setTime(10, 0)->toIso8601String();
        $op('op-shift-0001', $at, '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertCreated();
        $sale = ['client_uuid' => 'c-1', 'items' => [['variant_id' => $t['v2'], 'quantity' => 3]], 'payments' => [['method' => 'cash', 'amount' => 300]]];
        // الإعداد مقفول (الافتراضي): الفاتورة بتترفض ومابتنزلش الرصيد تحت الصفر
        $op('op-sale-0000', $at, '/api/sales', $sale + ['client_uuid' => 'c-0'], 'OFF-0000')->assertStatus(422);
        $this->assertSame(0, DB::table('sales')->count());
        $this->flushHeaders();
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['offline_allow_negative' => true]])->assertOk();
        $r1 = $op('op-sale-0001', $at, '/api/sales', $sale, 'OFF-0001')->assertCreated();
        // نفس العملية تاني (النت قطع قبل الرد): نفس النتيجة، من غير فاتورة تانية
        $r2 = $op('op-sale-0001', $at, '/api/sales', $sale, 'OFF-0001')->assertCreated()->assertHeader('X-Offline-Replayed', '1');
        $this->assertSame($r1->json('id'), $r2->json('id'));
        $this->assertSame(1, DB::table('sales')->count());
        // نفس الرقم على عملية تانية، أو من مستخدم تاني: مايرجعش رد الفاتورة (409)
        $op('op-sale-0001', $at, '/api/shifts/open', ['branch_id' => $t['a'], 'opening_cash' => 0])->assertStatus(409);
        $this->actingAs($t['manager'], 'sanctum')->withHeaders(['X-Offline-Op' => 'op-sale-0001'])->postJson('/api/sales', $sale)->assertStatus(409);
        $this->assertSame(1, DB::table('sales')->count());

        $row = DB::table('sales')->first();
        $this->assertSame('OFF-0001', $row->offline_ref);
        $this->assertSame(now()->subDay()->setTime(10, 0)->utc()->toDateString(), substr($row->created_at, 0, 10));
        $this->assertSame(-1, (int) DB::table('stock_levels')->where('variant_id', $t['v2'])->where('location_id', $t['a'])->value('quantity'));
        $this->assertTrue(DB::table('audit_logs')->where('event', 'offline_negative_stock')->exists());
        // البحث برقم الإيصال المؤقت
        $this->assertCount(1, $this->req($t, 'owner', 'get', '/api/sales?number=OFF-0001')->json('data'));
    }

    public function test_full_branch_isolation_option(): void
    {
        $t = $this->makeTenant();
        // المنتجات الموجودة: رصيدها في الفرع A بس ← بتبقى تبع A
        $this->req($t, 'owner', 'put', '/api/settings', ['settings' => ['branch_isolation' => true]])->assertOk();
        $hdr = fn ($b) => $this->actingAs($t['owner'], 'sanctum')->withHeader('X-Branch-Id', (string) $b);

        $inA = count($hdr($t['a'])->getJson('/api/products')->json('data'));
        $this->assertGreaterThan(0, $inA);
        $this->assertCount(0, $hdr($t['b'])->getJson('/api/products')->json('data'));

        // منتج جديد من فرع B بيبقى تبع B بس
        $p = $hdr($t['b'])->postJson('/api/products', ['name' => 'B Only', 'sale_price' => 50])->assertCreated();
        $this->assertSame($t['b'], $p->json('branch_scope'));
        $this->assertCount(1, $hdr($t['b'])->getJson('/api/products')->json('data'));
        $this->assertCount($inA, $hdr($t['a'])->getJson('/api/products')->json('data'));

        // مورد ومصروف كل فرع لوحده
        $hdr($t['a'])->postJson('/api/suppliers', ['name' => 'Supplier A'])->assertCreated();
        $this->assertCount(0, $hdr($t['b'])->getJson('/api/suppliers')->json('data'));
        $this->assertCount(1, $hdr($t['a'])->getJson('/api/suppliers')->json('data'));
        // المالك يخلي المورد مشترك
        $sid = $hdr($t['a'])->getJson('/api/suppliers')->json('data.0.id');
        $hdr($t['a'])->putJson("/api/suppliers/$sid", ['branch_scope' => 0])->assertOk()->assertJsonPath('branch_scope', 0);
        $this->assertCount(1, $hdr($t['b'])->getJson('/api/suppliers')->json('data'));
        $hdr($t['b'])->putJson("/api/suppliers/$sid", ['branch_scope' => $t['a']])->assertOk();
        $this->assertCount(0, $hdr($t['b'])->getJson('/api/suppliers')->json('data'));

        // الكاشير (فرع A) مايقدرش يبيع منتج فرع B
        $this->open($t, 'cashier', $t['a']);
        $vB = DB::table('product_variants')->where('product_id', $p->json('id'))->value('id');
        if ($vB) {
            $this->flushHeaders();
            $this->sell($t, 'cashier', [['variant_id' => $vB, 'quantity' => 1]], 50)->assertStatus(422);
        }

        // المالك يقدر يخلي منتج مشترك
        $this->flushHeaders();
        $hdr($t['b'])->putJson('/api/products/' . $p->json('id'), ['branch_scope' => 0])->assertOk();
        $this->assertCount($inA + 1, $hdr($t['a'])->getJson('/api/products')->json('data'));
        // التقارير المجمّعة شغالة من غير فلترة
        $hdr($t['a'])->getJson('/api/reports/overview')->assertOk();
    }
}

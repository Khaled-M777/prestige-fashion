<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\TenantSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Picqer\Barcode\BarcodeGeneratorSVG;

/**
 * بيانات الفاتورة جاهزة للطباعة: JSON للواجهة، أو صفحة HTML مقاس 58/80 مم للطابعة الحرارية.
 */
class ReceiptController extends Controller
{
    public function show(Request $request, $id)
    {
        $sale = Sale::with('user:id,name', 'customer:id,name,phone', 'payments', 'items.variant.product', 'items.variant.size', 'items.variant.color', 'returns', 'exchanges')
            ->findOrFail($id);
        abort_unless($request->user()->canAccessBranch($sale->branch_id), 403, 'ليس لديك صلاحية على هذه الفاتورة.');

        $data = $this->build($sale);

        if ($request->query('format') === 'html') {
            return response($this->html($data), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        unset($data['barcode_value']);

        return response()->json($data);
    }

    /** HTML الإيصال لفاتورة متحمّلة بعلاقاتها (بيترجع مع البيع على طول عشان الطباعة تبقى أسرع) */
    public function htmlFor(Sale $sale): string
    {
        return $this->html($this->build($sale));
    }

    private function build(Sale $sale): array
    {
        $tenant = Tenant::findOrFail(app(CurrentTenant::class)->id());
        $s = TenantSettings::for($tenant);
        $branch = Branch::withTrashed()->find($sale->branch_id);
        $fmt = fn ($v) => Money::fmt(Money::cents($v));

        // إيصال الفرع: اسمه ولوجو وتذييل خاصين بيه لو اتحددوا، وإلا بتاعة المحل
        $receipt = $s['receipt'];
        if ($branch?->receipt_logo) {
            $receipt['logo'] = $branch->receipt_logo;
        }

        return [
            'store' => [
                'name' => $branch?->receipt_name ?: $tenant->name, 'phone' => $s['store_phone'], 'address' => $s['store_address'],
                'tax_number' => $s['tax_number'], 'currency' => $tenant->currency,
            ],
            'header' => $s['receipt']['header'],
            'footer' => $branch?->receipt_footer ?: $s['receipt']['footer'],
            'paper_width_mm' => $s['receipt']['paper_width_mm'],
            'show_barcode' => $s['receipt']['show_barcode'],
            'style' => self::style($receipt),
            'branch' => ['name' => $branch?->name, 'phone' => $branch?->phone, 'address' => $branch?->address],
            'sale' => [
                'number' => $sale->number,
                'status' => $sale->status,
                'date' => $sale->created_at->copy()->setTimezone($tenant->timezone ?: 'UTC')->format('Y-m-d H:i'),
                'cashier' => $sale->user?->name,
                'customer' => $sale->customer?->name,
                'customer_phone' => $sale->customer?->phone,
                'offline_ref' => $sale->offline_ref,
            ],
            'items' => $sale->items->map(fn ($i) => [
                'name' => $i->variant?->product?->name,
                'attributes' => trim(($i->variant?->size?->name ?? '') . ' ' . ($i->variant?->color?->name ?? '')),
                'barcode' => $i->variant?->barcode,
                'quantity' => $i->quantity,
                'unit_price' => $fmt($i->unit_price),
                'discount' => $fmt($i->discount),
                'line_total' => $fmt($i->line_total),
            ])->values()->all(),
            'totals' => [
                'subtotal' => $fmt($sale->subtotal), 'discount' => $fmt($sale->discount_total), 'total' => $fmt($sale->total),
                'tax_rate' => $sale->tax_rate !== null ? (float) $sale->tax_rate : null, 'tax' => $fmt($sale->tax_total ?? 0),
                'paid' => $fmt($sale->paid_total), 'change' => $fmt($sale->change_due),
            ],
            'payments' => $sale->payments->map(fn ($p) => ['method' => $p->method, 'amount' => $fmt($p->amount)])->values()->all(),
            'returned_total' => $fmt($sale->returns->sum('refund_total')),
            // الاستبدالات على الفاتورة: رقمها وتاريخها والفرق اللي اتدفع/رجع
            'exchanges' => $sale->exchanges()->orderBy('id')->get()->map(fn ($x) => [
                'number' => $x->number,
                'date' => $x->created_at->copy()->setTimezone($tenant->timezone ?: 'UTC')->format('Y-m-d H:i'),
                'difference' => $fmt($x->difference),
                'method' => $x->method,
            ])->all(),
            // العروض اللي اتطبقت (بتظهر تحت الخصم)
            'promotions' => \App\Models\PromotionRedemption::where('sale_id', $sale->id)
                ->join('promotions', 'promotions.id', '=', 'promotion_redemptions.promotion_id')
                ->get(['promotions.name', 'promotions.label', 'promotion_redemptions.amount'])
                ->map(fn ($r) => ['name' => $r->label ?: $r->name, 'amount' => $fmt($r->amount)])->values()->all(),
            'barcode_value' => $sale->number,
        ];
    }

    /** إعدادات الشكل بعد ما نتأكد إنها في الحدود المسموحة */
    private static function style(array $r): array
    {
        $int = fn ($v, $def, $min, $max) => max($min, min($max, (int) ($v ?? $def)));
        $logo = is_string($r['logo'] ?? null) && preg_match('/^data:image\/(png|jpeg);base64,[A-Za-z0-9+\/=]+$/', $r['logo']) ? $r['logo'] : null;

        return [
            'logo' => $logo,
            'logo_width' => $int($r['logo_width'] ?? null, 60, 20, 100),
            'show_name' => (bool) ($r['show_name'] ?? true),
            'font_size' => $int($r['font_size'] ?? null, 12, 9, 18),
            'title_size' => $int($r['title_size'] ?? null, 16, 10, 32),
            'total_size' => $int($r['total_size'] ?? null, 14, 10, 28),
            'bold' => (bool) ($r['bold'] ?? false),
            'print_width' => isset($r['print_width']) && $r['print_width'] !== null ? $int($r['print_width'], 72, 30, 80) : null,
            'offset' => $int($r['offset'] ?? null, 0, -30, 30),
        ];
    }

    /** معاينة الإيصال بإعدادات لسه ماتحفظتش (فاتورة تجريبية) */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'settings' => ['sometimes', 'array'],
            'settings.store_phone' => ['nullable', 'string', 'max:30'],
            'settings.store_address' => ['nullable', 'string', 'max:255'],
            'settings.tax_number' => ['nullable', 'string', 'max:50'],
            'settings.receipt' => ['sometimes', 'array'],
            'settings.receipt.header' => ['sometimes', 'array', 'max:5'],
            'settings.receipt.header.*' => ['nullable', 'string', 'max:60'],
            'settings.receipt.footer' => ['nullable', 'string', 'max:200'],
            'settings.receipt.show_barcode' => ['sometimes', 'boolean'],
            'settings.receipt.paper_width_mm' => ['sometimes', \Illuminate\Validation\Rule::in([58, 80])],
        ] + SettingsController::receiptStyleRules());

        $tenant = Tenant::findOrFail(app(CurrentTenant::class)->id());
        $s = array_replace_recursive(TenantSettings::for($tenant), $data['settings'] ?? []);
        $r = $s['receipt'];
        $header = array_values(array_filter(array_map(fn ($x) => trim((string) $x), $data['settings']['receipt']['header'] ?? $r['header']), fn ($x) => $x !== ''));
        $branch = $request->user()->branches()->first() ?? Branch::first();

        $html = $this->html([
            'store' => ['name' => $data['name'] ?? $tenant->name, 'phone' => $s['store_phone'], 'address' => $s['store_address'], 'tax_number' => $s['tax_number'], 'currency' => $tenant->currency],
            'header' => $header,
            'footer' => $r['footer'],
            'paper_width_mm' => (int) $r['paper_width_mm'],
            'show_barcode' => (bool) $r['show_barcode'],
            'style' => self::style($r),
            'branch' => ['name' => $branch?->name ?? 'الفرع الرئيسي', 'phone' => $branch?->phone, 'address' => $branch?->address],
            'sale' => ['number' => 'S-000123', 'status' => 'completed', 'date' => now()->setTimezone($tenant->timezone ?: 'UTC')->format('Y-m-d H:i'), 'cashier' => $request->user()->name, 'customer' => null],
            'items' => [
                ['name' => 'تيشرت بيزيك', 'attributes' => 'M أسود', 'barcode' => '', 'quantity' => 2, 'unit_price' => '250.00', 'discount' => '0.00', 'line_total' => '500.00'],
                ['name' => 'جينز سليم', 'attributes' => '32 أزرق', 'barcode' => '', 'quantity' => 1, 'unit_price' => '850.00', 'discount' => '50.00', 'line_total' => '800.00'],
            ],
            'totals' => ['subtotal' => '1350.00', 'discount' => '50.00', 'total' => '1300.00', 'tax_rate' => null, 'tax' => '0.00', 'paid' => '1500.00', 'change' => '200.00'],
            'payments' => [['method' => 'cash', 'amount' => '1500.00']],
            'returned_total' => '0.00',
            'exchanges' => [],
            'promotions' => [],
            'barcode_value' => 'S-000123',
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function barcode(string $value): string
    {
        try {
            $svg = (new BarcodeGeneratorSVG())->getBarcode($value, BarcodeGeneratorSVG::TYPE_CODE_128, 1.5, 30);
            $svg = preg_replace('/<\?xml.*?\?>|<!DOCTYPE.*?>/s', '', $svg);
            if (preg_match('/<svg[^>]*\swidth="([\d.]+)"[^>]*\sheight="([\d.]+)"/', $svg, $m) && ! str_contains($svg, 'viewBox')) {
                $svg = preg_replace('/<svg\s/', '<svg viewBox="0 0 ' . $m[1] . ' ' . $m[2] . '" preserveAspectRatio="none" ', $svg, 1);
            }

            return trim($svg);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * أجزاء الإيصال الثابتة (الراس والتنسيق والتذييل) لفرع معيّن: الجهاز بيحفظها
     * عشان يطبع إيصال بنفس الشكل بالظبط لو النت قطع.
     */
    public function offlineTemplate(?Branch $branch): array
    {
        $tenant = Tenant::findOrFail(app(CurrentTenant::class)->id());
        $s = TenantSettings::for($tenant);
        $receipt = $s['receipt'];
        if ($branch?->receipt_logo) {
            $receipt['logo'] = $branch->receipt_logo;
        }
        $d = [
            'store' => ['name' => $branch?->receipt_name ?: $tenant->name, 'phone' => $s['store_phone'], 'address' => $s['store_address'], 'tax_number' => $s['tax_number'], 'currency' => $tenant->currency],
            'header' => $s['receipt']['header'],
            'footer' => $branch?->receipt_footer ?: $s['receipt']['footer'],
            'paper_width_mm' => $s['receipt']['paper_width_mm'],
            'show_barcode' => false,
            'style' => self::style($receipt),
            'branch' => ['name' => $branch?->name, 'phone' => $branch?->phone, 'address' => $branch?->address],
            'sale' => ['number' => '', 'status' => 'completed', 'date' => '', 'cashier' => null, 'customer' => null],
            'items' => [], 'payments' => [], 'returned_total' => '0.00', 'exchanges' => [], 'promotions' => [],
            'totals' => ['subtotal' => '0', 'discount' => '0', 'total' => '0', 'tax_rate' => null, 'tax' => '0', 'paid' => '0', 'change' => '0'],
            'barcode_value' => '',
        ];

        return $this->html($d, true) + ['tax' => ! empty($s['tax']['enabled']) ? (float) $s['tax']['rate'] : null];
    }

    private function html(array $d, bool $parts = false): string|array
    {
        $w = (int) $d['paper_width_mm'];
        $st = $d['style'] ?? self::style([]);
        $fs = $st['font_size'];
        // الطابعات الحرارية مابتطبعش على عرض الورق كله (80مم بتطبع حوالي 72مم)، فبنحط الكلام في المنطقة دي ونقدر نزحزحه
        $pw = min($w, $st['print_width'] ?? ($w === 58 ? 48 : 72));
        $ml = max(0, round(($w - $pw) / 2 + $st['offset'], 1));
        $small = max(8, $fs - 2);
        $cur = e($d['store']['currency']);
        // الأرقام والتواريخ بتتكتب شمال ليمين جوه الكلام العربي
        $n = fn ($v) => '<bdi dir="ltr">' . e($v) . '</bdi>';
        $row = fn (string $a, string $b, string $cls = '') => '<div class="r' . ($cls ? ' ' . $cls : '') . '"><span>' . $a . '</span><span class="v">' . $b . '</span></div>';

        // ---- الراس ----
        $head = $st['logo'] ? '<div class="logo"><img src="' . $st['logo'] . '" alt=""></div>' : '';
        if ($st['show_name'] || ! $st['logo']) {
            $head .= '<div class="name" style="font-size:' . $st['title_size'] . 'px">' . e($d['store']['name']) . '</div>';
        }
        foreach ($d['header'] as $h) {
            $head .= '<div class="c">' . e($h) . '</div>';
        }
        $branchLine = array_filter([$d['branch']['name'], $d['branch']['address'] ?: $d['store']['address']]);
        if ($branchLine) {
            $head .= '<div class="c s">' . e(implode(' - ', $branchLine)) . '</div>';
        }
        $phone = $d['branch']['phone'] ?? null ?: $d['store']['phone'];
        if ($phone) {
            $head .= '<div class="c s">ت: ' . $n($phone) . '</div>';
        }
        if ($d['store']['tax_number']) {
            $head .= '<div class="c s">الرقم الضريبي: ' . $n($d['store']['tax_number']) . '</div>';
        }

        // ---- بيانات الفاتورة ----
        $meta = ($d['sale']['status'] === 'voided' ? '<div class="void">*** فاتورة ملغاة ***</div>' : '')
            . $row('فاتورة رقم', '<b>' . $n($d['sale']['number']) . '</b>')
            . (! empty($d['sale']['offline_ref']) ? $row('إيصال أوفلاين', $n($d['sale']['offline_ref'])) : '')
            . $row('التاريخ', $n($d['sale']['date']))
            . ($d['sale']['cashier'] ? $row('الكاشير', e($d['sale']['cashier'])) : '')
            . ($d['sale']['customer'] ? $row('العميل', e($d['sale']['customer'])) : '')
            . (! empty($d['sale']['customer_phone']) ? $row('تليفون العميل', $n($d['sale']['customer_phone'])) : '');

        // ---- الأصناف ----
        $items = '';
        $count = 0;
        foreach ($d['items'] as $i) {
            $count += (int) $i['quantity'];
            $attrs = $i['attributes'] !== '' ? '<span class="at"> (<bdi>' . e($i['attributes']) . '</bdi>)</span>' : '';
            $items .= '<div class="it"><div class="in">' . e($i['name']) . $attrs . '</div>'
                . $row($n((int) $i['quantity'] . ' × ' . $i['unit_price']), '<b>' . $n($i['line_total']) . '</b>', 's2')
                . ((float) $i['discount'] > 0 ? $row('خصم', $n('-' . $i['discount']), 's2') : '')
                . '</div>';
        }

        // ---- الحساب ----
        $tot = $row('عدد القطع', $n($count), 's');
        if ((float) $d['totals']['discount'] > 0 || ! empty($d['promotions'])) {
            $tot .= $row('الإجمالي قبل الخصم', $n($d['totals']['subtotal']));
        }
        if ((float) $d['totals']['discount'] > 0) {
            $tot .= $row('الخصم', $n('-' . $d['totals']['discount']));
        }
        foreach ($d['promotions'] ?? [] as $pr) {
            $tot .= $row('🎁 ' . e($pr['name']), (float) $pr['amount'] > 0 ? $n('-' . $pr['amount']) : '', 's');
        }
        if (($d['totals']['tax_rate'] ?? null) && (float) $d['totals']['tax'] > 0) {
            $rate = rtrim(rtrim(number_format((float) $d['totals']['tax_rate'], 2, '.', ''), '0'), '.');
            $tot .= $row('شامل ضريبة ' . $n($rate . '%'), $n($d['totals']['tax']), 's');
        }
        $total = '<div class="total" style="font-size:' . $st['total_size'] . 'px"><span>الإجمالي</span><span>' . $n($d['totals']['total']) . ' <small>' . $cur . '</small></span></div>';

        $pay = '';
        foreach ($d['payments'] as $p) {
            $name = ['cash' => 'كاش', 'card' => 'كارت', 'wallet' => 'محفظة', 'transfer' => 'تحويل', 'credit' => 'آجل'][$p['method']] ?? $p['method'];
            $pay .= $row('المدفوع ' . e($name), $n($p['amount']));
        }
        if ((float) $d['totals']['change'] > 0) {
            $pay .= $row('الباقي', '<b>' . $n($d['totals']['change']) . '</b>');
        }
        foreach ($d['exchanges'] ?? [] as $x) {
            $diff = (float) $x['difference'];
            $label = 'استبدال ' . $x['number'] . ' (' . $x['date'] . ')';
            $pay .= $row(e($label), $n($diff == 0 ? 'بدون فرق' : ($diff > 0 ? 'دفع ' . $x['difference'] : 'رجع ' . ltrim($x['difference'], '-'))));
        }
        if ((float) $d['returned_total'] > 0) {
            $pay .= $row('مرتجعات', $n('-' . $d['returned_total']));
        }

        $foot = ($d['footer'] ? '<div class="c foot">' . nl2br(e($d['footer'])) . '</div>' : '')
            . ($d['show_barcode'] ? '<div class="bc">' . $this->barcode($d['barcode_value']) . '<div class="c s">' . $n($d['sale']['number']) . '</div></div>' : '');

        $muted = $st['bold'] ? '#000' : '#222';
        $footText = $d['footer'] ? '<div class="c foot">' . nl2br(e($d['footer'])) . '</div>' : '';
        $css = "@page{size:{$w}mm auto;margin:0}*{box-sizing:border-box;margin:0;padding:0}"
            . "html,body{background:#fff}"
            . "body{width:{$pw}mm;margin:0 0 0 {$ml}mm;padding:1mm 1mm 3mm;font:{$fs}px/1.45 Tahoma,Arial,sans-serif;color:#000" . ($st['bold'] ? ';font-weight:bold' : '') . '}'
            . "b{font-weight:bold}bdi{unicode-bidi:isolate}"
            . ".logo img{display:block;margin:0 auto 1.5mm;width:{$st['logo_width']}%;height:auto}"
            . '.name{text-align:center;font-weight:bold;letter-spacing:.5px;margin-bottom:1mm}'
            . '.c{text-align:center}.s{font-size:' . $small . 'px;color:' . $muted . '}'
            . '.r{display:flex;justify-content:space-between;align-items:baseline;gap:3mm}.r .v{white-space:nowrap;text-align:left}'
            . '.r.s,.r.s2{font-size:' . $small . 'px}.r.s{color:' . $muted . '}'
            . '.sep{border-top:1px dashed #000;margin:1.5mm 0}.sep2{border-top:2px solid #000;margin:1.5mm 0}'
            . '.it{padding:1mm 0;border-bottom:1px dotted #777}.it:last-child{border-bottom:0}.in{font-weight:bold}.at{font-weight:normal;font-size:' . $small . 'px}'
            . '.total{display:flex;justify-content:space-between;align-items:center;border:2px solid #000;border-radius:1.5mm;padding:1mm 2mm;margin:1.5mm 0;font-weight:bold}.total small{font-size:.7em}'
            . '.void{text-align:center;font-weight:bold;font-size:' . ($fs + 2) . 'px;margin:1mm 0}'
            . '.foot{margin-top:2mm;white-space:normal}.bc{margin-top:2mm}.bc svg{width:100%;height:12mm;display:block}';

        if ($parts) {
            return ['css' => $css, 'head' => $head, 'footer' => $footText, 'currency' => $d['store']['currency'], 'total_size' => $st['total_size']];
        }

        // الصفحة نفسها شمال-ليمين عشان الهامش من الشمال يتطبق، والكلام جوه يمين-لشمال
        // (لو الصفحة RTL المتصفح بيتجاهل الهامش الشمال ويلزق الكلام في اليمين فيتقص)
        return '<!doctype html><html lang="ar" dir="ltr"><head><meta charset="utf-8"><title>' . e($d['sale']['number']) . '</title><style>' . $css . '</style></head><body><main dir="rtl">'
            . $head . '<div class="sep2"></div>' . $meta . '<div class="sep"></div>' . $items . '<div class="sep"></div>'
            . $tot . $total . $pay . '<div class="sep"></div>' . $foot
            . '</main></body></html>';
    }
}

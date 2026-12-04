<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Support\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Picqer\Barcode\BarcodeGeneratorSVG;

/**
 * ملصقات الباركود الجاهزة للطباعة: بيرجع صفحة HTML فيها ملصق لكل نسخة،
 * والواجهة تفتحها وتطبع (مقاس الملصق بالملّي من الطلب، الافتراضي 50×30).
 */
class LabelController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.variant_id' => ['required', 'integer'],
            'items.*.copies' => ['integer', 'min:1', 'max:500'],
            'width_mm' => ['integer', 'min:20', 'max:200'],
            'height_mm' => ['integer', 'min:15', 'max:200'],
        ]);

        $width = $data['width_mm'] ?? 50;
        $height = $data['height_mm'] ?? 30;

        $items = collect($data['items']);
        abort_if($items->sum(fn ($i) => $i['copies'] ?? 1) > 2000, 422, 'الحد الأقصى 2000 ملصق في الطلب الواحد.');

        $ids = $items->pluck('variant_id')->unique()->values();
        $variants = ProductVariant::with(['product', 'size', 'color'])->whereIn('id', $ids)->get()->keyBy('id');
        abort_if($variants->count() !== $ids->count(), 422, 'بعض المتغيرات غير موجودة.');

        $tenant = app(CurrentTenant::class)->get();
        $currency = e($tenant?->currency ?? '');
        $generator = new BarcodeGeneratorSVG();

        $labels = '';
        foreach ($items as $item) {
            $v = $variants[$item['variant_id']];
            $price = number_format((float) $v->effectiveSalePrice($v->product), 2, '.', '');
            $attrs = e(trim(($v->size?->name ?? '') . ' ' . ($v->color?->name ?? '')));
            $name = e(mb_strimwidth($v->product->name, 0, 40, '…'));
            $svg = $this->svg($generator, $v->barcode, $height);

            $label = <<<HTML
<div class="label">
  <div class="name">{$name}</div>
  <div class="attrs">{$attrs}</div>
  <div class="bc">{$svg}</div>
  <div class="code">{$this->digits($v->barcode)}</div>
  <div class="price">{$price} {$currency}</div>
</div>
HTML;
            $labels .= str_repeat($label, $item['copies'] ?? 1);
        }

        $html = <<<HTML
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>Labels</title>
<style>
  @page { size: {$width}mm {$height}mm; margin: 0; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: Arial, sans-serif; }
  .label { width: {$width}mm; height: {$height}mm; padding: 1.5mm 2mm; page-break-after: always;
           overflow: hidden; text-align: center; display: flex; flex-direction: column; justify-content: space-between; }
  .name { font-size: 9pt; font-weight: bold; line-height: 1.1; }
  .attrs { font-size: 8pt; }
  .bc svg { width: 100%; height: 9mm; display: block; }
  .code { font-size: 7pt; letter-spacing: 1px; direction: ltr; }
  .price { font-size: 11pt; font-weight: bold; }
</style>
</head>
<body>
{$labels}
</body>
</html>
HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function digits(string $code): string
    {
        return e($code);
    }

    private function svg(BarcodeGeneratorSVG $generator, string $code, int $heightMm): string
    {
        // EAN-13 لو الباركود صالح، وإلا Code128 (للباركود اللي اتدخل يدوياً)
        try {
            $svg = ctype_digit($code) && strlen($code) === 13
                ? $generator->getBarcode($code, $generator::TYPE_EAN_13, 2, 40)
                : $generator->getBarcode($code, $generator::TYPE_CODE_128, 2, 40);
        } catch (\Throwable) {
            $svg = $generator->getBarcode($code, $generator::TYPE_CODE_128, 2, 40);
        }

        // نشيل الـ xml header ونضمن viewBox عشان الرسم يتمدد مع مقاس الملصق
        $svg = preg_replace('/<\?xml.*?\?>|<!DOCTYPE.*?>/s', '', $svg);

        if (! str_contains($svg, 'viewBox') && preg_match('/<svg[^>]*\swidth="([\d.]+)"[^>]*\sheight="([\d.]+)"/', $svg, $m)) {
            $svg = preg_replace('/<svg\s/', '<svg viewBox="0 0 ' . $m[1] . ' ' . $m[2] . '" preserveAspectRatio="none" ', $svg, 1);
        }

        return trim($svg);
    }
}

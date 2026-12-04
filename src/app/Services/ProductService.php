<?php

namespace App\Services;

use App\Models\Color;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Size;
use App\Support\Barcode;
use App\Support\Counter;

class ProductService
{
    /** باركود جديد غير مستخدم (بنتخطى أي رقم اتدخل يدوياً قبل كده) */
    public function nextBarcode(int $tenantId): string
    {
        do {
            $code = Barcode::ean13(Counter::next($tenantId, 'barcode'));
        } while (ProductVariant::withTrashed()->where('barcode', $code)->exists());

        return $code;
    }

    /** كود منتج جديد بيعمله السيستم لوحده (P0001، P0002 ...)، وبيتخطى أي كود موجود قبل كده */
    public function nextCode(int $tenantId): string
    {
        do {
            $code = sprintf('P%04d', Counter::next($tenantId, 'product_code'));
        } while (Product::withoutGlobalScopes()->withTrashed()->where('tenant_id', $tenantId)->where('code', $code)->exists());

        return $code;
    }

    /** SKU = كود الموديل-كود المقاس-كود اللون، ولو اتكرر بنضيف رقم */
    public function makeSku(Product $product, ?Size $size, ?Color $color): string
    {
        $base = implode('-', array_filter([$product->code, $size?->code, $color?->code]));
        $sku = $base;
        $n = 1;

        while (ProductVariant::withTrashed()->where('sku', $sku)->exists()) {
            $sku = $base . '-' . (++$n);
        }

        return $sku;
    }

    /** @param array{barcode?:?string,cost_price?:mixed,sale_price?:mixed,is_active?:bool} $attrs */
    public function createVariant(Product $product, ?int $sizeId, ?int $colorId, array $attrs = []): ProductVariant
    {
        $existing = ProductVariant::withTrashed()
            ->where('product_id', $product->id)
            ->when($sizeId, fn ($q) => $q->where('size_id', $sizeId), fn ($q) => $q->whereNull('size_id'))
            ->when($colorId, fn ($q) => $q->where('color_id', $colorId), fn ($q) => $q->whereNull('color_id'))
            ->first();

        abort_if($existing && ! $existing->trashed(), 422, 'المقاس واللون دول موجودين بالفعل في المنتج ده.');

        // كان اتمسح قبل كده: بنرجّعه بنفس الباركود والـ SKU (عشان الملصقات القديمة وتاريخ البيع يفضلوا شغالين)
        if ($existing) {
            $existing->restore();
            $update = ['is_active' => $attrs['is_active'] ?? true];
            foreach (['cost_price', 'sale_price'] as $k) {
                if (array_key_exists($k, $attrs)) {
                    $update[$k] = $attrs[$k];
                }
            }
            if (! empty($attrs['barcode'])) {
                $update['barcode'] = $attrs['barcode'];
            }
            $existing->update($update);

            return $existing->fresh();
        }

        $size = $sizeId ? Size::find($sizeId) : null;
        $color = $colorId ? Color::find($colorId) : null;

        return $product->variants()->create([
            'size_id' => $sizeId,
            'color_id' => $colorId,
            'sku' => $this->makeSku($product, $size, $color),
            'barcode' => ($attrs['barcode'] ?? null) ?: $this->nextBarcode($product->tenant_id),
            'cost_price' => $attrs['cost_price'] ?? null,
            'sale_price' => $attrs['sale_price'] ?? null,
            'is_active' => $attrs['is_active'] ?? true,
        ]);
    }
}

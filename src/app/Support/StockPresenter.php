<?php

namespace App\Support;

use App\Models\ProductVariant;

class StockPresenter
{
    public static function variant(?ProductVariant $v): ?array
    {
        if (! $v) {
            return null;
        }

        return [
            'id' => $v->id,
            'sku' => $v->sku,
            'barcode' => $v->barcode,
            'product' => $v->product?->name,
            'product_code' => $v->product?->code,
            'size' => $v->size?->name,
            'color' => $v->color?->name,
        ];
    }

    public static function location(string $type, int $id, array $names): array
    {
        return ['type' => $type, 'id' => $id, 'name' => $names[$type][$id] ?? null];
    }
}

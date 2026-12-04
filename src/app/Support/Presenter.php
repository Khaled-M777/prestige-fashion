<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;

/** تنسيق المنتجات والمتغيرات للـ API، مع إخفاء سعر التكلفة عن اللي مالوش صلاحية */
class Presenter
{
    public static function canSeeCost(User $user): bool
    {
        return $user->can('products.update') || $user->can('reports.financial');
    }

    public static function variant(ProductVariant $v, Product $product, bool $withCost): array
    {
        $out = [
            'id' => $v->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_code' => $product->code,
            'sku' => $v->sku,
            'barcode' => $v->barcode,
            'size' => $v->size ? ['id' => $v->size->id, 'code' => $v->size->code, 'name' => $v->size->name] : null,
            'color' => $v->color ? ['id' => $v->color->id, 'code' => $v->color->code, 'name' => $v->color->name] : null,
            'sale_price' => $v->effectiveSalePrice($product),
            'is_active' => (bool) $v->is_active,
        ];

        if ($withCost) {
            $out['cost_price'] = $v->effectiveCostPrice($product);
        }

        return $out;
    }

    public static function product(Product $p, bool $withCost): array
    {
        $out = [
            'id' => $p->id,
            'name' => $p->name,
            'code' => $p->code,
            'description' => $p->description,
            'season' => $p->season,
            'category' => $p->category ? ['id' => $p->category->id, 'name' => $p->category->name] : null,
            'branch_scope' => (int) ($p->branch_scope ?? 0),
            'sale_price' => $p->sale_price,
            'is_active' => (bool) $p->is_active,
            'variants' => $p->variants->map(fn ($v) => self::variant($v, $p, $withCost))->values()->all(),
        ];

        if ($withCost) {
            $out['cost_price'] = $p->cost_price;
        }

        return $out;
    }
}

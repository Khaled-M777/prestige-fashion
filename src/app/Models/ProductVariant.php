<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use Auditable, BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = ['size_id', 'color_id', 'sku', 'barcode', 'cost_price', 'sale_price', 'is_active'];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed()->withoutGlobalScope(\App\Models\Scopes\BranchIsolationScope::class);
    }

    public function size(): BelongsTo
    {
        return $this->belongsTo(Size::class);
    }

    public function color(): BelongsTo
    {
        return $this->belongsTo(Color::class);
    }

    /** سعر البيع الفعلي: سعر المتغير لو متحدد، وإلا سعر المنتج */
    public function effectiveSalePrice(?Product $product = null): ?string
    {
        return $this->sale_price ?? ($product ?? $this->product)->sale_price;
    }

    public function effectiveCostPrice(?Product $product = null): ?string
    {
        return $this->cost_price ?? ($product ?? $this->product)->cost_price;
    }

    // إنشاء المتغيرات بالعشرات مع المنتج: بنسجل بس التعديل (سعر/باركود) والحذف
    public function auditEvents(): array
    {
        return ['updated', 'deleted', 'restored'];
    }
}

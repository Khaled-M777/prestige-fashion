<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnlineOrder extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['new', 'confirmed', 'shipped', 'delivered', 'cancelled', 'returned'];

    /** الحالات اللي الطلب فيها لسه "حاجز" كميات من غير ما يتخصم من المخزون */
    public const RESERVING = ['new', 'confirmed'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'stock_deducted' => 'boolean',
            'confirmed_at' => 'datetime', 'shipped_at' => 'datetime', 'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime', 'returned_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OnlineOrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OnlineOrderEvent::class)->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }
}

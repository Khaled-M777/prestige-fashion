<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** دفعة من متجر ليك (إيراد المنصة). مش تابع لعزل المتاجر لأنه بيانات المنصة نفسها. */
class PlatformPayment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['paid_on' => 'date', 'period_from' => 'date', 'period_to' => 'date', 'months' => 'integer', 'amount' => 'decimal:2'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class)->withTrashed();
    }
}

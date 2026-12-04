<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class SaleExchangeItem extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = ['defective' => 'boolean'];
}

<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use Auditable, BelongsToTenant, SoftDeletes;

    // الرصيد بيتغير من LedgerService بس، مش من مدخلات المستخدم
    protected $fillable = ['name', 'phone', 'email', 'address', 'notes', 'credit_limit', 'is_active', 'branch_id', 'branch_scope'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'credit_limit' => 'decimal:2'];
    }

    // الرصيد له دفتر حسابات خاص، فمش بنكرره هنا
    public function auditExclude(): array
    {
        return ['balance'];
    }
}

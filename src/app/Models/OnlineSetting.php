<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** إعدادات ربط الموقع لكل محل (منفصلة عن الإعدادات العامة عشان سر الـ webhook مايظهرش لأي موظف) */
class OnlineSetting extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $hidden = ['webhook_secret'];

    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'stock_branch_ids' => 'array'];
    }

    public static function current(): self
    {
        return static::firstOrCreate([], ['webhook_secret' => 'whsec_' . Str::random(40)]);
    }
}

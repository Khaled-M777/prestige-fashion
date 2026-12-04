<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** سجل تدقيق: بيتكتب مرة واحدة ومابيتعدلش ولا بيتمسح أبداً */
class AuditLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Audit log entries are immutable.'));
        static::deleting(fn () => throw new \LogicException('Audit log entries are immutable.'));
    }
}

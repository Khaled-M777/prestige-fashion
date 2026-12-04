<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** مفتاح ربط الموقع بالمحل. المفتاح نفسه بيظهر مرة واحدة وقت إنشائه، والمتخزن الهاش بس. */
class StoreApiKey extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id'];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return array{0: StoreApiKey, 1: string} [السجل, المفتاح الكامل] */
    public static function generate(string $name, ?int $userId): array
    {
        $plain = 'sk_live_' . Str::random(40);
        $key = static::create([
            'name' => $name,
            'key_prefix' => substr($plain, 0, 14),
            'key_hash' => hash('sha256', $plain),
            'created_by' => $userId,
        ]);

        return [$key, $plain];
    }
}

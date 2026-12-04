<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use Auditable, BelongsToTenant, HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    // tenant_id و is_owner و is_super_admin مش fillable عمداً: مايتحددوش من مدخلات المستخدم أبداً
    protected $fillable = ['name', 'username', 'email', 'password', 'phone', 'locale'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_owner' => 'boolean',
            'is_active' => 'boolean',
            'is_super_admin' => 'boolean',
        ];
    }

    /** اسم المستخدم: حروف إنجليزي صغيرة وأرقام و . _ - (من 3 لـ 30) */
    public const USERNAME_REGEX = '/^[a-z0-9][a-z0-9._-]{2,29}$/';

    protected static function booted(): void
    {
        // حسابات قديمة/اختبارات اتعملت بإيميل بس: ناخد اسم مستخدم من أول الإيميل
        static::creating(function (User $u) {
            if (empty($u->username) && ! empty($u->email)) {
                $u->username = static::availableUsername($u->tenant_id, explode('@', $u->email)[0]);
            }
        });
    }

    public function setUsernameAttribute(?string $value): void
    {
        $this->attributes['username'] = $value === null ? null : mb_strtolower(trim($value));
    }

    /** أول اسم متاح جوه نفس المحل (ahmed، ahmed2، ...) */
    public static function availableUsername(?int $tenantId, string $base): string
    {
        $base = strtolower(preg_replace('/[^a-z0-9._-]/i', '', $base));
        $base = strlen($base) >= 3 ? substr($base, 0, 30) : 'user' . random_int(100, 999);
        $exists = fn ($n) => static::withoutGlobalScopes()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id'))
            ->where('username', $n)->exists();

        $name = $base;
        for ($i = 2; $exists($name); $i++) {
            $name = substr($base, 0, 26) . $i;
        }

        return $name;
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class)->withTimestamps();
    }

    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouse')->withTimestamps();
    }

    /** الأونر يدخل أي فرع، والباقي بس الفروع المسموحة ليهم */
    public function canAccessBranch(int $branchId): bool
    {
        return $this->is_owner || $this->branches()->where('branches.id', $branchId)->exists();
    }

    public function canAccessWarehouse(int $warehouseId): bool
    {
        return $this->is_owner || $this->warehouses()->where('warehouses.id', $warehouseId)->exists();
    }

    // كلمة السر بتتسجل بحدث منفصل (password_reset) من غير قيمتها
    public function auditExclude(): array
    {
        return ['last_login_at', 'email_verified_at'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    /** أيام سماح بعد انتهاء الاشتراك قبل ما النظام يقفل (بيظهر للعميل تنبيه طول الفترة دي) */
    public const GRACE_DAYS = 5;

    /** قبل الانتهاء بكام يوم يبدأ التنبيه */
    public const WARN_DAYS = 7;

    protected $fillable = [
        'name', 'slug', 'currency', 'timezone', 'locale',
        'status', 'trial_ends_at', 'settings',
        'plan', 'subscription_ends_at', 'max_branches', 'contact_name', 'contact_phone', 'notes',
        'price', 'billing_months',
    ];

    // كلمة سر قفل الإعدادات مابتطلعش في أي رد
    protected $hidden = ['settings_pin'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'disabled_features' => 'array',
            'trial_ends_at' => 'datetime',
            'subscription_ends_at' => 'date',
            'max_branches' => 'integer',
            'billing_months' => 'integer',
            'price' => 'decimal:2',
        ];
    }

    public function isActive(): bool
    {
        return $this->blockReason() === null;
    }

    /** null = شغال، غير كده رسالة توضح ليه المتجر مقفول */
    public function blockReason(): ?string
    {
        if ($this->status !== 'active') {
            return 'اشتراك المتجر موقوف. كلّم الدعم الفني.';
        }

        if ($this->subscription_ends_at && now()->startOfDay()->gt($this->subscription_ends_at->copy()->addDays(self::GRACE_DAYS))) {
            return 'اشتراك المتجر انتهى. جدّد الاشتراك عشان تكمل.';
        }

        return null;
    }

    /** أيام متبقية على الانتهاء (سالب = عدّى تاريخ الانتهاء)، null = بدون تاريخ */
    public function daysLeft(): ?int
    {
        return $this->subscription_ends_at
            ? (int) now()->startOfDay()->diffInDays($this->subscription_ends_at->copy()->startOfDay(), false)
            : null;
    }

    /** suspended | expired | grace | expiring | active | unlimited */
    public function subscriptionState(): string
    {
        if ($this->status !== 'active') {
            return 'suspended';
        }

        $days = $this->daysLeft();

        return match (true) {
            $days === null => 'unlimited',
            $days < -self::GRACE_DAYS => 'expired',
            $days < 0 => 'grace',
            $days <= self::WARN_DAYS => 'expiring',
            default => 'active',
        };
    }

    public function subscriptionInfo(): array
    {
        return [
            'plan' => $this->plan,
            'ends_at' => $this->subscription_ends_at?->toDateString(),
            'days_left' => $this->daysLeft(),
            'grace_days' => self::GRACE_DAYS,
            'state' => $this->subscriptionState(),
            'max_branches' => $this->max_branches,
            'price' => $this->price,
            'billing_months' => $this->billing_months,
        ];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}

<?php

namespace App\Support;

use App\Models\Tenant;
use Spatie\Permission\PermissionRegistrar;

/**
 * يحمل العميل (Tenant) الحالي طول مدة الطلب، ويضبط معاه "فريق" حزمة الصلاحيات
 * عشان أدوار كل عميل تفضل معزولة عن التانيين.
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($tenant?->getKey());
        }
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    /**
     * تنفيذ كود باعتبار عميل معين، وبعدها الرجوع للحالة السابقة.
     * مفيد في الـ seeders والـ jobs والاختبارات.
     */
    public function runAs(?Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            return $callback();
        } finally {
            $this->set($previous);
        }
    }
}

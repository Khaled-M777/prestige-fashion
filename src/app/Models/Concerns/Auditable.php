<?php

namespace App\Models\Concerns;

use App\Support\Audit;

/**
 * أي موديل بيستخدم الـ trait ده بيتسجل له تلقائياً: إضافة / تعديل (القديم والجديد) / حذف / استرجاع.
 * للتخصيص عرّف في الموديل: auditEvents() و auditExclude().
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function ($m) {
            if (in_array('created', $m->auditEvents(), true)) {
                Audit::log('created', $m, [], $m->auditValues($m->getAttributes()));
            }
        });

        static::updated(function ($m) {
            if (! in_array('updated', $m->auditEvents(), true)) {
                return;
            }
            $keys = array_keys($m->auditValues($m->getChanges()));
            if (! $keys) {
                return;
            }
            $old = [];
            $new = [];
            foreach ($keys as $k) {
                $old[$k] = $m->getOriginal($k);
                $new[$k] = $m->getAttribute($k);
            }
            Audit::log('updated', $m, $old, $new);
        });

        static::deleted(function ($m) {
            if (in_array('deleted', $m->auditEvents(), true)) {
                Audit::log('deleted', $m);
            }
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(function ($m) {
                if (in_array('restored', $m->auditEvents(), true)) {
                    Audit::log('restored', $m);
                }
            });
        }
    }

    public function auditEvents(): array
    {
        return ['created', 'updated', 'deleted', 'restored'];
    }

    public function auditExclude(): array
    {
        return [];
    }

    private function auditValues(array $attributes): array
    {
        $skip = array_merge(
            ['id', 'tenant_id', 'password', 'remember_token', 'created_at', 'updated_at', 'deleted_at'],
            $this->auditExclude()
        );

        $out = [];
        foreach ($attributes as $k => $v) {
            if (! in_array($k, $skip, true)) {
                $out[$k] = $this->hasCast($k) || $this->isDateAttribute($k) ? $this->getAttribute($k) : $v;
            }
        }

        return $out;
    }
}

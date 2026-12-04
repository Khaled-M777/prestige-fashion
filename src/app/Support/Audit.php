<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * نقطة التسجيل الوحيدة لسجل التدقيق. فشل التسجيل ماينفعش يوقف العملية الأساسية.
 */
class Audit
{
    public static function log(
        string $event,
        ?Model $subject = null,
        array $old = [],
        array $new = [],
        ?string $note = null,
        ?int $tenantId = null,
        ?int $userId = null,
    ): void {
        try {
            $request = app()->bound('request') ? request() : null;

            // أي حاجة بتتعمل من إدارة المنصة مابتظهرش في سجل عمليات المحل
            if (($request && $request->is('api/admin', 'api/admin/*')) || auth()->user()?->is_super_admin) {
                return;
            }

            $tenantId ??= app(CurrentTenant::class)->id();
            if (! $tenantId) {
                return;
            }


            AuditLog::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'user_id' => $userId ?? auth()->id(),
                'event' => $event,
                'subject_type' => $subject ? Str::snake(class_basename($subject)) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $subject ? self::label($subject) : null,
                'old_values' => $old ?: null,
                'new_values' => $new ?: null,
                'note' => $note !== null ? mb_substr($note, 0, 255) : null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function label(Model $m): ?string
    {
        foreach (['name', 'code', 'number', 'email'] as $f) {
            $v = $m->getAttribute($f);
            if ($v !== null && $v !== '') {
                return mb_substr((string) $v, 0, 255);
            }
        }

        return null;
    }
}

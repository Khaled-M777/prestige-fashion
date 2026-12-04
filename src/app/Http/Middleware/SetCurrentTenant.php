<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * بيحدد العميل الحالي من المستخدم المسجل دخوله، ويرفض الحسابات الموقوفة.
 * كل مسارات النظام اللي بتلمس بيانات العميل لازم تعدي عليه.
 */
class SetCurrentTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user, 401, 'غير مصرح.');
        abort_unless($user->tenant_id, 403, 'هذا الحساب غير مرتبط بمتجر.');
        abort_unless($user->is_active, 403, 'هذا الحساب موقوف.');

        abort_if($user->is_super_admin, 403, 'حساب إدارة المنصة مالوش صلاحية على بيانات المتاجر.');

        $tenant = Tenant::find($user->tenant_id);
        abort_unless($tenant, 403, 'المتجر غير موجود.');
        $blocked = $tenant->blockReason();
        abort_if($blocked !== null, 403, $blocked ?? '');

        $context = app(CurrentTenant::class);
        $context->set($tenant);

        // لغة رسائل التحقق حسب لغة العميل (ar/en)
        app()->setLocale(in_array($tenant->locale, ['ar', 'en'], true) ? $tenant->locale : 'ar');

        try {
            return $next($request);
        } finally {
            // لا نسيب عميل "عالق" في الذاكرة بعد انتهاء الطلب
            $context->set(null);
        }
    }
}

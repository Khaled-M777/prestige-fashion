<?php

namespace App\Http\Middleware;

use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * مسارات إدارة المنصة: لحساب السوبر أدمن بس (مش تابع لأي متجر).
 * مفيش عميل حالي هنا، فلازم أي استعلام على بيانات متجر يحدد tenant_id بنفسه.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user && $user->is_super_admin && $user->tenant_id === null && $user->is_active, 403, 'غير مصرح.');

        app(CurrentTenant::class)->set(null);
        app()->setLocale('ar');

        return $next($request);
    }
}

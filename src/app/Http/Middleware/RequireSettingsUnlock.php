<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\CurrentTenant;
use App\Support\SettingsLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الإعدادات مقفولة بكلمة سر: لازم تصريح ساري (423 لو مفيش) */
class RequireSettingsUnlock
{
    public function handle(Request $request, Closure $next): Response
    {
        $tid = app(CurrentTenant::class)->id();
        $tenant = $tid ? Tenant::find($tid) : null;

        if ($tenant && SettingsLock::enabled($tenant) && ! SettingsLock::valid($request, $tenant->id)) {
            return response()->json(['message' => 'الإعدادات مقفولة. اكتب كلمة سر الإعدادات الأول.', 'code' => 'settings_locked'], 423);
        }

        return $next($request);
    }
}

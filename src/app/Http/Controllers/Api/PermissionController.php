<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    /** كتالوج الصلاحيات مجمّع حسب القسم، لشاشة إدارة الأدوار */
    public function index(): JsonResponse
    {
        // الصلاحيات اللي تبع مزايا مقفولة في باقة المحل مابتظهرش في شاشة الأدوار
        $tenant = app(\App\Support\CurrentTenant::class)->get();
        $out = [];
        foreach (Permissions::grouped() as $group => $perms) {
            $left = \App\Support\Features::filterPermissions($tenant, $perms);
            if ($left) {
                $out[$group] = $left;
            }
        }

        return response()->json($out);
    }
}

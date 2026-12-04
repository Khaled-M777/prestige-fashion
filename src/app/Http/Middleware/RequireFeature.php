<?php

namespace App\Http\Middleware;

use App\Support\CurrentTenant;
use App\Support\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** المسار ده تبع ميزة لازم تكون مفتوحة للمحل: ->middleware(RequireFeature::class.':online') */
class RequireFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! Features::has(app(CurrentTenant::class)->get(), $feature)) {
            return response()->json(['message' => 'الميزة دي مش مفعّلة في باقة المحل.', 'code' => 'feature_disabled', 'feature' => $feature], 403);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\StoreApiKey;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * مسارات الموقع (/api/storefront): الموقع بيبعت مفتاح المحل في الهيدر X-Store-Key.
 * المفتاح ده سري ويتحط في سيرفر الموقع (Node.js) بس، مش في كود المتصفح.
 */
class AuthenticateStoreKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->header('X-Store-Key', '');
        abort_if(strlen($plain) < 20, 401, 'مفتاح الربط مطلوب.');

        $key = StoreApiKey::withoutGlobalScopes()->where('key_hash', hash('sha256', $plain))->whereNull('revoked_at')->first();
        abort_unless($key, 401, 'مفتاح الربط غير صحيح أو اتلغى.');

        $tenant = Tenant::find($key->tenant_id);
        abort_unless($tenant, 401, 'مفتاح الربط غير صحيح.');
        $blocked = $tenant->blockReason();
        abort_if($blocked !== null, 403, $blocked ?? '');
        abort_unless(\App\Support\Features::has($tenant, 'online'), 403, 'ربط الموقع مش مفعّل في باقة المحل.');

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinutes(5))) {
            StoreApiKey::withoutGlobalScopes()->whereKey($key->id)->update(['last_used_at' => now()]);
        }

        $ctx = app(CurrentTenant::class);
        $ctx->set($tenant);
        app()->setLocale('ar');
        $request->attributes->set('store_key_id', $key->id);

        try {
            return $next($request);
        } finally {
            $ctx->set(null);
        }
    }
}

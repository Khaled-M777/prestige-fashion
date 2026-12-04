<?php

namespace App\Providers;

use App\Support\CurrentTenant;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Support\BranchContext::class);
        // نسخة واحدة طول الطلب
        $this->app->singleton(CurrentTenant::class);
    }

    public function boot(): void
    {
        // حد منفصل للعمليات الحساسة في إدارة المنصة. (throttle:10,1 العادي كان بيشارك نفس العدّاد مع حد المجموعة 120
        // فكل طلب بيتحسب مرتين والحد الفعلي بيبقى 5 بس)
        RateLimiter::for('admin-sensitive', fn (Request $r) => Limit::perMinute(10)->by('admin-sensitive:' . ($r->user()?->id ?? $r->ip())));

        // أونر المتجر عنده كل الصلاحيات تلقائياً. غيره بيتحدد بالأدوار.
        Gate::before(function ($user, $ability) {
            // ميزة مقفولة للمحل من إدارة المنصة: مقفولة على الكل، حتى الأونر
            if (($user->tenant_id ?? null) && \App\Support\Features::blocksAbility(app(\App\Support\CurrentTenant::class)->get() ?? $user->tenant, $ability)) {
                return false;
            }

            return ($user->is_owner ?? false) ? true : null;
        });
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Http\Middleware\SetCurrentTenant;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** مدة صلاحية التوكن (بعدها لازم الجهاز يسجل دخول من جديد) */
    private const TOKEN_DAYS = 14;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store' => ['nullable', 'string', 'max:60'],   // كود المحل (فاضي = حساب إدارة المنصة)
            'username' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $store = mb_strtolower(trim($data['store'] ?? ''));
        $username = mb_strtolower(trim($data['username']));

        // قفل مؤقت بعد 5 محاولات فاشلة لنفس الحساب من نفس الجهاز (حماية من تخمين كلمة السر)
        $limiterKey = 'login:' . $store . '|' . $username . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $seconds = RateLimiter::availableIn($limiterKey);

            return response()->json([
                'message' => "محاولات كتير غلط. جرب تاني بعد {$seconds} ثانية.",
                'retry_after' => $seconds,
            ], 429);
        }

        // كود المحل + اسم المستخدم (مش حساسين لحروف كبيرة/صغيرة)
        if ($store === '') {
            $user = User::whereNull('tenant_id')->where('is_super_admin', true)->where('username', $username)->first();
        } else {
            $tenantId = Tenant::where('slug', $store)->value('id');
            $user = $tenantId ? User::where('tenant_id', $tenantId)->where('username', $username)->first() : null;
        }

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($limiterKey, 300);

            if ($user && $user->tenant_id) {
                Audit::log('login_failed', $user, [], [], null, $user->tenant_id, $user->id);
                if (RateLimiter::attempts($limiterKey) >= 5) {
                    Audit::log('login_locked', $user, [], [], 'قفل مؤقت بعد محاولات فاشلة', $user->tenant_id, $user->id);
                }
            }

            throw ValidationException::withMessages(['username' => ['كود المحل أو اسم المستخدم أو كلمة السر غلط.']]);
        }

        RateLimiter::clear($limiterKey);

        abort_unless($user->is_active, 403, 'هذا الحساب موقوف.');

        // حساب إدارة المنصة (مش تابع لأي متجر)
        if ($user->is_super_admin && $user->tenant_id === null) {
            $user->forceFill(['last_login_at' => now()])->save();
            $token = $user->createToken('platform-admin', ['admin'], now()->addHours(12))->plainTextToken;

            return response()->json(['token' => $token, 'user' => $this->adminPayload($user)]);
        }

        $tenant = $user->tenant_id ? Tenant::find($user->tenant_id) : null;
        abort_unless($tenant, 403, 'الحساب غير مرتبط بمتجر.');
        $blocked = $tenant->blockReason();
        abort_if($blocked !== null, 403, $blocked ?? '');

        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->createToken($data['device_name'] ?? 'pos', ['*'], now()->addDays(self::TOKEN_DAYS))->plainTextToken;

        Audit::log('login', $user, [], [], $data['device_name'] ?? null, $tenant->id, $user->id);

        $payload = app(CurrentTenant::class)->runAs($tenant, fn () => $this->payload($user));

        return response()->json(['token' => $token, 'user' => $payload, 'device_key' => self::deviceKey($tenant->id)]);
    }

    /**
     * مفتاح الجهاز: بيتدّي للجهاز بعد أول دخول ناجح على المحل، وبيسمح له يعرض قايمة الموظفين في شاشة الدخول.
     * أي حد معاه كود المحل بس (من غير ما يكون دخل قبل كده من الجهاز ده) مايقدرش يشوف أسماء الموظفين.
     */
    private static function deviceKey(int $tenantId): string
    {
        return $tenantId . '.' . hash_hmac('sha256', 'pos-device|' . $tenantId, (string) config('app.key'));
    }

    /** قايمة الموظفين النشطين لشاشة الدخول (الجهاز لازم يكون دخل على المحل ده قبل كده) */
    public function staff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store' => ['required', 'string', 'max:60'],
            'device_key' => ['required', 'string', 'max:200'],
        ]);
        $tenant = Tenant::where('slug', mb_strtolower(trim($data['store'])))->first();
        abort_unless($tenant && hash_equals(self::deviceKey($tenant->id), $data['device_key']), 403, 'الجهاز ده محتاج دخول بالاسم مرة الأول.');
        abort_if($tenant->blockReason() !== null, 403, $tenant->blockReason() ?? '');

        $users = User::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->whereNotNull('username')
            ->orderByDesc('is_owner')->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'username', 'is_owner']);

        return response()->json([
            'store' => $tenant->name,
            'data' => $users->map(fn ($u) => ['username' => $u->username, 'name' => $u->name, 'is_owner' => (bool) $u->is_owner])->values(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }

    /** تسجيل خروج من كل الأجهزة (مفيد لو جهاز اتسرق أو اتفقد) */
    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();
        Audit::log('logout_all', $request->user());

        return response()->json(['message' => 'تم تسجيل الخروج من كل الأجهزة.']);
    }

    /** تغيير كلمة السر بمعرفة المستخدم نفسه: بيطلب القديمة وبيطلّع باقي الأجهزة */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'max:100', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['كلمة السر الحالية غير صحيحة.']]);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => ['كلمة السر الجديدة لازم تختلف عن الحالية.']]);
        }

        $user->forceFill(['password' => $data['password']])->save();
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();
        Audit::log('password_changed', $user);

        return response()->json(['message' => 'تم تغيير كلمة السر، وتم تسجيل الخروج من باقي الأجهزة.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->is_super_admin && $user->tenant_id === null) {
            abort_unless($user->is_active, 403, 'هذا الحساب موقوف.');

            return response()->json($this->adminPayload($user));
        }

        // باقي الحسابات: نفس فحوصات المتجر (موقوف/اشتراك منتهي) قبل ما نرجّع البيانات
        return app(SetCurrentTenant::class)->handle($request, fn () => response()->json($this->payload($user)));
    }

    private function adminPayload(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'username' => $user->username, 'is_super_admin' => true, 'is_owner' => false, 'permissions' => [], 'branches' => [], 'warehouses' => []];
    }

    /** بيانات المستخدم اللي الواجهة محتاجاها: صلاحياته وفروعه ومخازنه */
    private function payload(User $user): array
    {
        $isOwner = (bool) $user->is_owner;

        $branches = $isOwner
            ? Branch::where('is_active', true)->get(['id', 'name', 'code'])
            : $user->branches()->where('branches.is_active', true)->get(['branches.id', 'branches.name', 'branches.code']);

        $warehouses = ! \App\Support\Features::has($user->tenant, 'warehouses') ? collect() : ($isOwner
            ? Warehouse::where('is_active', true)->get(['id', 'name', 'code'])
            : $user->warehouses()->where('warehouses.is_active', true)->get(['warehouses.id', 'warehouses.name', 'warehouses.code']));

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'is_owner' => $isOwner,
            'tenant' => $user->tenant ? array_merge($user->tenant->only(['id', 'name', 'slug', 'currency', 'timezone', 'locale']), ['subscription' => $user->tenant->subscriptionInfo(), 'require_customer' => (bool) data_get($user->tenant->settings, 'require_customer'), 'branch_isolation' => (bool) data_get($user->tenant->settings, 'branch_isolation')]) : null,
            'branches' => $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'code' => $b->code])->values(),
            'warehouses' => $warehouses->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'code' => $w->code])->values(),
            'permissions' => \App\Support\Features::filterPermissions($user->tenant, $isOwner
                ? Permissions::all()
                : $user->getAllPermissions()->pluck('name')->values()->all()),
            'features' => \App\Support\Features::enabled($user->tenant),
        ];
    }
}

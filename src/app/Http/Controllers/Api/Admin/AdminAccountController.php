<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** حساب إدارة المنصة نفسه: تغيير الاسم واسم المستخدم وكلمة السر من الشاشة (لازم كلمة السر الحالية) */
class AdminAccountController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (is_string($request->input('username'))) {
            $request->merge(['username' => mb_strtolower(trim($request->input('username')))]);
        }
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'name' => ['sometimes', 'string', 'max:255'],
            'username' => ['sometimes', 'string', 'regex:' . User::USERNAME_REGEX],
            'password' => ['sometimes', 'nullable', 'string', 'max:100', 'confirmed', Password::min(12)->letters()->numbers()],
        ], [
            'username.regex' => 'اسم المستخدم لازم يكون حروف إنجليزي صغيرة وأرقام (من 3 لـ 30)، من غير مسافات.',
        ]);

        $key = 'admin-account:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['current_password' => ['محاولات كتير غلط. استنى ' . RateLimiter::availableIn($key) . ' ثانية.']]);
        }
        if (! Hash::check($data['current_password'], $user->password)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['current_password' => ['كلمة السر الحالية غلط.']]);
        }
        RateLimiter::clear($key);

        $changes = [];
        if (isset($data['name']) && trim($data['name']) !== '') {
            $changes['name'] = trim($data['name']);
        }
        if (isset($data['username']) && $data['username'] !== $user->username) {
            // أسماء حسابات المنصة مايتكرروش
            $taken = User::withoutGlobalScopes()->whereNull('tenant_id')->where('username', $data['username'])->where('id', '!=', $user->id)->exists();
            if ($taken) {
                throw ValidationException::withMessages(['username' => ['اسم المستخدم ده مستخدم.']]);
            }
            $changes['username'] = $data['username'];
        }
        $pwChanged = false;
        if (! empty($data['password'])) {
            if (Hash::check($data['password'], $user->password)) {
                throw ValidationException::withMessages(['password' => ['كلمة السر الجديدة لازم تختلف عن الحالية.']]);
            }
            $changes['password'] = $data['password'];
            $pwChanged = true;
        }

        if ($changes) {
            $user->forceFill($changes)->save();
        }
        // تغيير كلمة السر أو اسم المستخدم بيخرّج باقي الأجهزة، والجهاز ده بيفضل داخل
        if ($pwChanged || isset($changes['username'])) {
            $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();
        }

        return response()->json([
            'name' => $user->name,
            'username' => $user->username,
            'message' => $changes ? 'اتحفظ ✓' . (($pwChanged || isset($changes['username'])) ? ' وأي جهاز تاني كان داخل على المنصة خرج.' : '') : 'مفيش تغيير.',
        ]);
    }
}

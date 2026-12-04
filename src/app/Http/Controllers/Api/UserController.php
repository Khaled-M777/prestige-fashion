<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\Delegation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'username' => $u->username,
            'phone' => $u->phone,
            'is_owner' => (bool) $u->is_owner,
            'is_active' => (bool) $u->is_active,
            'last_login_at' => $u->last_login_at,
            'roles' => $u->roles->pluck('name')->values()->all(),
            'branch_ids' => $u->branches->pluck('id')->values()->all(),
            'warehouse_ids' => $u->warehouses->pluck('id')->values()->all(),
        ];
    }

    /** قواعد التحقق المشتركة: أي رقم دور أو فرع أو مخزن لازم يكون تبع نفس العميل */
    private function accessRules(): array
    {
        $tid = $this->tenantId();

        return [
            'role_ids' => ['array'],
            'role_ids.*' => ['integer', Rule::exists('roles', 'id')->where('tenant_id', $tid)],
            'branch_ids' => ['array'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->where('tenant_id', $tid)],
            'warehouse_ids' => ['array'],
            'warehouse_ids.*' => ['integer', Rule::exists('warehouses', 'id')->where('tenant_id', $tid)],
        ];
    }

    /** يتأكد إن الأدوار المطلوبة مايمنحش بيها المستخدم الحالي أكتر من صلاحياته */
    private function resolveRoles(Request $request, array $roleIds): \Illuminate\Support\Collection
    {
        $roles = Role::where('tenant_id', $this->tenantId())->with('permissions')->whereIn('id', $roleIds)->get();

        $needed = $roles->flatMap(fn ($r) => $r->permissions->pluck('name'))->unique()->values()->all();
        Delegation::assertCanGrant($request->user(), $needed);

        return $roles;
    }

    /** لقطة من صلاحيات الوصول (أدوار/فروع/مخازن) للمقارنة في سجل التدقيق */
    private function accessSnapshot(User $u): array
    {
        $u->unsetRelations();

        return [
            'roles' => $u->roles()->pluck('name')->sort()->values()->all(),
            'branch_ids' => $u->branches()->pluck('branches.id')->sort()->values()->all(),
            'warehouse_ids' => $u->warehouses()->pluck('warehouses.id')->sort()->values()->all(),
        ];
    }

    public function index(): JsonResponse
    {
        $users = User::with(['roles', 'branches', 'warehouses'])->orderBy('name')->paginate(50);

        return response()->json([
            'data' => $users->getCollection()->map(fn ($u) => $this->present($u))->values(),
            'meta' => ['current_page' => $users->currentPage(), 'last_page' => $users->lastPage(), 'total' => $users->total()],
        ]);
    }

    /** اسم المستخدم بيتخزن بحروف صغيرة، وفريد جوه المحل بس */
    private function usernameRules(?int $ignoreId = null): array
    {
        return ['string', 'max:30', 'regex:' . User::USERNAME_REGEX,
            Rule::unique('users', 'username')->where('tenant_id', $this->tenantId())->ignore($ignoreId)];
    }

    private const MESSAGES = [
        'username.regex' => 'اسم المستخدم لازم يكون حروف إنجليزي صغيرة وأرقام (من 3 لـ 30)، من غير مسافات. مسموح كمان . و _ و -',
        'username.unique' => 'اسم المستخدم ده مستخدم لموظف تاني في المحل.',
    ];

    private function normalizeUsername(Request $request): void
    {
        if (is_string($request->input('username'))) {
            $request->merge(['username' => mb_strtolower(trim($request->input('username')))]);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeUsername($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => array_merge(['required'], $this->usernameRules()),
            'password' => ['required', 'string', 'max:100', Password::min(8)->letters()->numbers()],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ] + $this->accessRules(), self::MESSAGES, ['username' => 'اسم المستخدم']);

        $roles = $this->resolveRoles($request, $data['role_ids'] ?? []);

        $user = User::create(collect($data)->only(['name', 'username', 'password', 'phone'])->all());
        $user->forceFill(['is_active' => $data['is_active'] ?? true, 'is_owner' => false])->save();

        $user->syncRoles($roles);
        $user->branches()->sync($data['branch_ids'] ?? []);
        $user->warehouses()->sync($data['warehouse_ids'] ?? []);

        Audit::log('user_access_set', $user, [], $this->accessSnapshot($user));

        return response()->json($this->present($user->load(['roles', 'branches', 'warehouses'])), 201);
    }

    public function show(string $id): JsonResponse
    {
        $user = User::with(['roles', 'branches', 'warehouses'])->findOrFail($id);

        return response()->json($this->present($user));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);

        // الأونر ماحدش يعدل عليه غير أونر
        abort_if($user->is_owner && ! $request->user()->is_owner, 403, 'لا يمكنك تعديل حساب الأونر.');

        $this->normalizeUsername($request);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'username' => array_merge(['sometimes'], $this->usernameRules($user->id)),
            'password' => ['sometimes', 'string', 'max:100', Password::min(8)->letters()->numbers()],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
        ] + $this->accessRules(), self::MESSAGES, ['username' => 'اسم المستخدم']);

        if (isset($data['is_active']) && ! $data['is_active'] && $user->id === $request->user()->id) {
            abort(422, 'لا يمكنك إيقاف حسابك بنفسك.');
        }

        $roles = array_key_exists('role_ids', $data) ? $this->resolveRoles($request, $data['role_ids']) : null;
        $before = $this->accessSnapshot($user);

        $user->fill(collect($data)->only(['name', 'username', 'password', 'phone'])->all());
        if (array_key_exists('is_active', $data)) {
            $user->forceFill(['is_active' => $data['is_active']]);
        }
        $user->save();

        if ($roles !== null) {
            $user->syncRoles($roles);
        }
        if (array_key_exists('branch_ids', $data)) {
            $user->branches()->sync($data['branch_ids']);
        }
        if (array_key_exists('warehouse_ids', $data)) {
            $user->warehouses()->sync($data['warehouse_ids']);
        }

        $after = $this->accessSnapshot($user);
        if ($before !== $after) {
            Audit::log('user_access_changed', $user, $before, $after);
        }
        if (isset($data['password'])) {
            Audit::log('password_reset', $user);
        }

        // لو غيرنا الباسورد أو أوقفنا الحساب نلغي كل جلساته الحالية
        if (isset($data['password']) || (isset($data['is_active']) && ! $data['is_active'])) {
            $user->tokens()->delete();
        }

        return response()->json($this->present($user->fresh(['roles', 'branches', 'warehouses'])));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);

        abort_if($user->is_owner, 422, 'لا يمكن حذف حساب الأونر.');
        abort_if($user->id === $request->user()->id, 422, 'لا يمكنك حذف حسابك بنفسك.');

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'تم حذف المستخدم.']);
    }
}

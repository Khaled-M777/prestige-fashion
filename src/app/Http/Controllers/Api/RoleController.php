<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\Delegation;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    /** دايماً نجيب الدور من أدوار العميل الحالي بس (ماينفعش route model binding هنا) */
    private function findRole(int|string $id): Role
    {
        return Role::where('tenant_id', $this->tenantId())->with('permissions')->findOrFail($id);
    }

    private function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
        ];
    }

    public function index(): JsonResponse
    {
        $roles = Role::where('tenant_id', $this->tenantId())->with('permissions')->orderBy('name')->get();

        return response()->json($roles->map(fn ($r) => $this->present($r))->values());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('roles', 'name')->where('tenant_id', $this->tenantId())->where('guard_name', Permissions::GUARD),
            ],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

        $names = $data['permissions'] ?? [];
        Delegation::assertCanGrant($request->user(), $names);

        $role = Role::create([
            'name' => $data['name'],
            'guard_name' => Permissions::GUARD,
            'tenant_id' => $this->tenantId(),
        ]);
        $role->syncPermissions($names);

        Audit::log('role_created', $role, [], ['permissions' => collect($names)->sort()->values()->all()]);

        return response()->json($this->present($role->load('permissions')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $role = $this->findRole($id);

        $data = $request->validate([
            'name' => [
                'sometimes', 'string', 'max:100',
                Rule::unique('roles', 'name')->where('tenant_id', $this->tenantId())
                    ->where('guard_name', Permissions::GUARD)->ignore($role->id),
            ],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::exists('permissions', 'name')],
        ]);

        if (array_key_exists('permissions', $data)) {
            Delegation::assertCanGrant($request->user(), $data['permissions']);
        }

        $before = ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all()];

        if (isset($data['name'])) {
            $role->update(['name' => $data['name']]);
        }
        if (array_key_exists('permissions', $data)) {
            $role->syncPermissions($data['permissions']);
        }

        $role = $role->fresh('permissions');
        $after = ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all()];
        if ($before !== $after) {
            Audit::log('role_updated', $role, $before, $after);
        }

        return response()->json($this->present($role));
    }

    public function destroy(string $id): JsonResponse
    {
        $role = $this->findRole($id);

        if (DB::table(config('permission.table_names.model_has_roles'))->where('role_id', $role->id)->exists()) {
            abort(422, 'لا يمكن حذف دور مرتبط بمستخدمين. انقل المستخدمين لدور آخر أولاً.');
        }

        $role->delete();
        Audit::log('role_deleted', $role);

        return response()->json(['message' => 'تم حذف الدور.']);
    }
}

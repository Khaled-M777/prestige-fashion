<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Warehouse;
use App\Support\CurrentTenant;
use App\Support\LocationGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WarehouseController extends Controller
{
    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required', 'string', 'max:20',
                Rule::unique('warehouses', 'code')->where('tenant_id', $this->tenantId())->ignore($ignoreId),
            ],
            'phone' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_main' => ['boolean'],
            'is_active' => ['boolean'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = Warehouse::orderBy('name');

        $user = $request->user();
        if (! $user->is_owner && ! $user->can('warehouses.manage')) {
            $query->whereIn('id', $user->warehouses()->pluck('warehouses.id'));
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $warehouse = Warehouse::create($data);
        $this->keepSingleMain($warehouse);

        return response()->json($warehouse->fresh(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $warehouse = Warehouse::findOrFail($id);

        $rules = collect($this->rules($warehouse->id))
            ->map(fn ($r, $k) => in_array($k, ['is_active', 'is_main']) ? $r : array_merge(['sometimes'], $r))->all();
        $warehouse->update($request->validate($rules));
        $this->keepSingleMain($warehouse);

        return response()->json($warehouse->fresh());
    }

    public function destroy(string $id): JsonResponse
    {
        $warehouse = Warehouse::findOrFail($id);
        LocationGuard::assertLocationDeletable('warehouse', $warehouse->id);
        $warehouse->delete();

        return response()->json(['message' => 'تم حذف المخزن.']);
    }

    /** مخزن رئيسي واحد بس لكل عميل */
    private function keepSingleMain(Warehouse $warehouse): void
    {
        if ($warehouse->is_main) {
            Warehouse::where('id', '!=', $warehouse->id)->update(['is_main' => false]);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\CurrentTenant;
use App\Support\LocationGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // نفس الكود ممنوع يتكرر جوه نفس العميل (حتى لو فرع محذوف)
            'code' => [
                'required', 'string', 'max:20',
                Rule::unique('branches', 'code')->where('tenant_id', $this->tenantId())->ignore($ignoreId),
            ],
            'phone' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            // إيصال الفرع (فاضي = اسم ولوجو المحل من الإعدادات)
            'receipt_name' => ['nullable', 'string', 'max:100'],
            'receipt_footer' => ['nullable', 'string', 'max:200'],
            'receipt_logo' => ['nullable', 'string', 'max:300000', 'regex:/^data:image\/(png|jpeg);base64,[A-Za-z0-9+\/=]+$/'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $query = Branch::orderBy('name');

        // غير الأونر يشوف فروعه بس، إلا لو عنده صلاحية إدارة الفروع
        $user = $request->user();
        if (! $user->is_owner && ! $user->can('branches.manage')) {
            $query->whereIn('id', $user->branches()->pluck('branches.id'));
        }

        return response()->json($query->get());
    }

    /** حد الفروع النشطة حسب باقة المتجر (لو محدد) */
    private function assertBranchLimit(): void
    {
        // من غير ميزة «فروع متعددة» المحل له فرع واحد بس
        if (! \App\Support\Features::current('multi_branch') && Branch::where('is_active', true)->count() >= 1) {
            abort(422, 'باقتك بفرع واحد. كلّم الدعم الفني لو عايز تضيف فروع.');
        }
        $max = app(CurrentTenant::class)->get()?->max_branches;
        if ($max && Branch::where('is_active', true)->count() >= $max) {
            abort(422, "باقتك بتسمح بـ {$max} فرع نشط بس. كلّم الدعم الفني لزيادة الحد.");
        }
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        if ($data['is_active'] ?? true) {
            $this->assertBranchLimit();
        }
        $branch = Branch::create($data);

        return response()->json($branch->fresh(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $branch = Branch::findOrFail($id);

        $rules = collect($this->rules($branch->id))->map(fn ($r, $k) => $k === 'is_active' ? $r : array_merge(['sometimes'], $r))->all();
        $data = $request->validate($rules);
        if (! $branch->is_active && ! empty($data['is_active'])) {
            $this->assertBranchLimit();
        }
        $branch->update($data);

        return response()->json($branch->fresh());
    }

    public function destroy(string $id): JsonResponse
    {
        $branch = Branch::findOrFail($id);
        LocationGuard::assertLocationDeletable('branch', $branch->id);
        $branch->delete();

        return response()->json(['message' => 'تم حذف الفرع.']);
    }
}

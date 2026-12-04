<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\DefaultRoles;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * إدارة المتاجر (العملاء) من حساب السوبر أدمن: إضافة متجر جديد بأونر وفروع،
 * إيقاف/تفعيل، تجديد الاشتراك، حد الفروع، وإعادة تعيين كلمة سر الأونر.
 *
 * مهم: هنا مفيش "عميل حالي"، فأي استعلام على بيانات متجر بيحدد tenant_id صراحة.
 */
class TenantAdminController extends Controller
{
    private const CURRENCIES = ['EGP', 'SAR', 'AED', 'KWD', 'QAR', 'BHD', 'OMR', 'JOD', 'USD', 'EUR'];

    public function overview(): JsonResponse
    {
        $tenants = Tenant::all();
        $states = $tenants->countBy(fn (Tenant $t) => $t->subscriptionState());

        $since = now()->subDays(30);
        $sales = DB::table('sales')->where('status', 'completed')->where('created_at', '>=', $since)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total),0) as total')->first();

        return response()->json([
            'tenants' => $tenants->count(),
            'by_state' => [
                'active' => ($states['active'] ?? 0) + ($states['unlimited'] ?? 0),
                'expiring' => $states['expiring'] ?? 0,
                'grace' => $states['grace'] ?? 0,
                'expired' => $states['expired'] ?? 0,
                'suspended' => $states['suspended'] ?? 0,
            ],
            'branches' => Branch::withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)->count(),
            'users' => User::withoutGlobalScopes()->whereNotNull('tenant_id')->whereNull('deleted_at')->count(),
            'sales_30d' => ['invoices' => (int) $sales->n, 'total' => Money::fmt(Money::cents($sales->total))],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['active', 'expiring', 'grace', 'expired', 'suspended'])],
        ]);

        $query = Tenant::query()->orderBy('name');
        if (! empty($data['search'])) {
            $like = '%' . mb_strtolower($data['search']) . '%';
            $query->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(slug) LIKE ?', [$like])
                ->orWhere('contact_phone', 'like', $like));
        }
        $tenants = $query->get();
        $ids = $tenants->pluck('id');

        $branches = DB::table('branches')->whereIn('tenant_id', $ids)->whereNull('deleted_at')->where('is_active', true)
            ->groupBy('tenant_id')->selectRaw('tenant_id, COUNT(*) as n')->pluck('n', 'tenant_id');
        $users = DB::table('users')->whereIn('tenant_id', $ids)->whereNull('deleted_at')
            ->groupBy('tenant_id')->selectRaw('tenant_id, COUNT(*) as n')->pluck('n', 'tenant_id');
        $owners = DB::table('users')->whereIn('tenant_id', $ids)->whereNull('deleted_at')->where('is_owner', true)
            ->orderBy('id')->get(['tenant_id', 'id', 'name', 'username', 'phone', 'last_login_at'])->groupBy('tenant_id');
        $lastSale = DB::table('sales')->whereIn('tenant_id', $ids)->groupBy('tenant_id')
            ->selectRaw('tenant_id, MAX(created_at) as at')->pluck('at', 'tenant_id');
        $sales30 = DB::table('sales')->whereIn('tenant_id', $ids)->where('status', 'completed')->where('created_at', '>=', now()->subDays(30))
            ->groupBy('tenant_id')->selectRaw('tenant_id, COUNT(*) as n, COALESCE(SUM(total),0) as total')->get()->keyBy('tenant_id');

        $paid = DB::table('platform_payments')->whereIn('tenant_id', $ids)->groupBy('tenant_id')
            ->selectRaw('tenant_id, COALESCE(SUM(amount),0) as total, MAX(paid_on) as last_on')->get()->keyBy('tenant_id');

        $rows = $tenants->map(function (Tenant $t) use ($branches, $users, $owners, $lastSale, $sales30, $paid) {
            $owner = $owners->get($t->id)?->first();

            return array_merge($this->present($t), [
                'branches_count' => (int) ($branches[$t->id] ?? 0),
                'users_count' => (int) ($users[$t->id] ?? 0),
                'owner' => $owner ? ['id' => $owner->id, 'name' => $owner->name, 'username' => $owner->username, 'phone' => $owner->phone, 'last_login_at' => $this->iso($owner->last_login_at)] : null,
                'last_sale_at' => $this->iso($lastSale[$t->id] ?? null),
                'sales_30d' => [
                    'invoices' => (int) ($sales30[$t->id]->n ?? 0),
                    'total' => Money::fmt(Money::cents($sales30[$t->id]->total ?? 0)),
                ],
                'payments' => [
                    'total' => Money::fmt(Money::cents($paid[$t->id]->total ?? 0)),
                    'last_on' => $paid[$t->id]->last_on ?? null,
                ],
            ]);
        });

        if (! empty($data['state'])) {
            $rows = $rows->filter(fn ($r) => $data['state'] === 'active'
                ? in_array($r['subscription']['state'], ['active', 'unlimited'], true)
                : $r['subscription']['state'] === $data['state']);
        }

        return response()->json(['data' => $rows->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        // كود المحل واسم المستخدم بيتخزنوا بحروف صغيرة
        if (is_string($request->input('owner.username'))) {
            $request->merge(['owner' => array_merge((array) $request->input('owner'), ['username' => mb_strtolower(trim($request->input('owner.username')))])]);
        }
        if (is_string($request->input('slug'))) {
            $request->merge(['slug' => mb_strtolower(trim($request->input('slug')))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'unique:tenants,slug'],
            'currency' => ['nullable', Rule::in(self::CURRENCIES)],
            'timezone' => ['nullable', 'timezone'],
            'plan' => ['nullable', 'string', 'max:50'],
            'subscription_ends_at' => ['nullable', 'date_format:Y-m-d'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:500'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'billing_months' => ['nullable', 'integer', Rule::in([1, 3, 6, 12])],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'owner.name' => ['required', 'string', 'max:255'],
            'owner.username' => ['required', 'string', 'max:30', 'regex:' . User::USERNAME_REGEX],
            'owner.phone' => ['nullable', 'string', 'max:30'],
            'owner.password' => ['required', 'string', 'max:100', Password::min(8)->letters()->numbers()],
            'branches' => ['required', 'array', 'min:1', 'max:50'],
            'branches.*' => ['required', 'string', 'max:255', 'distinct'],
            'warehouse' => ['nullable', 'string', 'max:255'],
        ], [], [
            'owner.username' => 'اسم مستخدم الأونر', 'slug' => 'كود المحل', 'owner.password' => 'كلمة سر الأونر', 'owner.name' => 'اسم الأونر', 'branches' => 'الفروع',
        ]);

        abort_if(! empty($data['max_branches']) && count($data['branches']) > $data['max_branches'], 422, 'عدد الفروع أكبر من الحد المسموح للباقة.');

        $tenant = DB::transaction(function () use ($data) {
            $tenant = Tenant::create([
                'name' => $data['name'],
                'slug' => $data['slug'] ?? $this->uniqueSlug($data['name']),
                'currency' => $data['currency'] ?? 'EGP',
                'timezone' => $data['timezone'] ?? 'Africa/Cairo',
                'locale' => 'ar',
                'status' => 'active',
                'plan' => $data['plan'] ?? null,
                'subscription_ends_at' => $data['subscription_ends_at'] ?? null,
                'max_branches' => $data['max_branches'] ?? null,
                'price' => isset($data['price']) ? Money::fmt(Money::cents($data['price'])) : null,
                'billing_months' => $data['billing_months'] ?? null,
                'contact_name' => $data['contact_name'] ?? $data['owner']['name'],
                'contact_phone' => $data['contact_phone'] ?? ($data['owner']['phone'] ?? null),
                'notes' => $data['notes'] ?? null,
            ]);

            DefaultRoles::createFor($tenant);

            app(CurrentTenant::class)->runAs($tenant, function () use ($data, $tenant) {
                $branchIds = [];
                foreach (array_values($data['branches']) as $i => $name) {
                    $branchIds[] = Branch::create(['name' => $name, 'code' => 'BR' . ($i + 1)])->id;
                }
                $wh = Warehouse::create(['name' => $data['warehouse'] ?? 'المخزن الرئيسي', 'code' => 'WH1', 'is_main' => true]);

                $owner = User::forceCreate([
                    'name' => $data['owner']['name'],
                    'username' => $data['owner']['username'],
                    'phone' => $data['owner']['phone'] ?? null,
                    'password' => $data['owner']['password'],
                    'is_owner' => true,
                    'is_active' => true,
                ]);
                $owner->branches()->sync($branchIds);
                $owner->warehouses()->sync([$wh->id]);

                Audit::log('platform_tenant_created', $tenant, [], ['plan' => $tenant->plan, 'subscription_ends_at' => $tenant->subscription_ends_at?->toDateString()],
                    null, $tenant->id, request()->user()?->id);
            });

            return $tenant;
        });

        return response()->json($this->present($tenant->fresh()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        if (is_string($request->input('slug'))) {
            $request->merge(['slug' => mb_strtolower(trim($request->input('slug')))]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('tenants', 'slug')->ignore($tenant->id)],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'plan' => ['sometimes', 'nullable', 'string', 'max:50'],
            'subscription_ends_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'max_branches' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'billing_months' => ['sometimes', 'nullable', 'integer', Rule::in([1, 3, 6, 12])],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // المزايا المفتوحة للمحل (اللي مش في القايمة بتتقفل)
            'features' => ['sometimes', 'array'],
            'features.*' => ['string', Rule::in(\App\Support\Features::keys())],
        ]);

        if (array_key_exists('price', $data) && $data['price'] !== null) {
            $data['price'] = Money::fmt(Money::cents($data['price']));
        }
        if (array_key_exists('features', $data)) {
            $tenant->forceFill(['disabled_features' => array_values(array_diff(\App\Support\Features::keys(), $data['features']))]);
            unset($data['features']);
        }
        $before = $this->auditable($tenant);
        $tenant->update($data);
        $after = $this->auditable($tenant->fresh());

        $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
        if ($changed) {
            Audit::log('platform_subscription_changed', $tenant, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)),
                null, $tenant->id, $request->user()->id);
        }

        return response()->json($this->present($tenant->fresh()));
    }

    /**
     * تجديد: بيزوّد شهور من تاريخ الانتهاء (أو من النهارده لو كان انتهى).
     * ولو اتبعت payment بيتسجل كدفعة مربوطة بالفترة دي (في نفس العملية).
     */
    public function extend(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate(array_merge(
            ['months' => ['required', 'integer', 'min:1', 'max:36'], 'payment' => ['nullable', 'array']],
            BillingController::paymentRules('payment.')
        ));

        DB::transaction(function () use ($tenant, $data, $request) {
            $tenant = Tenant::whereKey($tenant->id)->lockForUpdate()->first();
            $from = $tenant->subscription_ends_at && $tenant->subscription_ends_at->gte(now()->startOfDay())
                ? $tenant->subscription_ends_at->copy()
                : now()->startOfDay();
            $to = $from->copy()->addMonthsNoOverflow($data['months']);
            $old = $tenant->subscription_ends_at?->toDateString();
            $tenant->update(['subscription_ends_at' => $to->toDateString()]);

            $note = "تجديد {$data['months']} شهر";
            if (! empty($data['payment'])) {
                $p = BillingController::record($tenant, $data['payment'], $request->user()->id, $data['months'], $from, $to);
                $note .= ' · دفعة ' . $p->amount;
            }

            Audit::log('platform_subscription_changed', $tenant, ['subscription_ends_at' => $old], ['subscription_ends_at' => $to->toDateString()],
                $note, $tenant->id, $request->user()->id);
        });

        return response()->json($this->present($tenant->fresh()));
    }

    /** لو الأونر نسي كلمة السر: كلمة سر جديدة + خروج من كل أجهزته */
    public function resetOwnerPassword(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate([
            'password' => ['required', 'string', 'max:100', Password::min(8)->letters()->numbers()],
        ]);

        $owner = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_owner', true)->whereNull('deleted_at')->orderBy('id')->first();
        abort_unless($owner, 422, 'المتجر ده مالوش أونر.');

        $owner->forceFill(['password' => $data['password'], 'is_active' => true])->save();
        $owner->tokens()->delete();
        Audit::log('platform_password_reset', $owner, [], [], 'من إدارة المنصة', $tenant->id, $request->user()->id);

        return response()->json(['message' => "تم تغيير كلمة سر {$owner->username} وتسجيل خروجه من كل الأجهزة."]);
    }

    /** كتالوج المزايا والباقات الجاهزة (لشاشة تعديل المتجر) */
    public function features(): JsonResponse
    {
        return response()->json(\App\Support\Features::catalog());
    }

    /** كلمة سر قفل إعدادات المتجر من إدارة المنصة: تحطها أو تغيّرها أو تشيلها (من غير ما تعرف القديمة) */
    public function settingsPin(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate(['pin' => ['nullable', 'string', 'min:4', 'max:32']]);

        $tenant->forceFill(['settings_pin' => ! empty($data['pin']) ? \Illuminate\Support\Facades\Hash::make($data['pin']) : null])->save();

        return response()->json([
            'settings_locked' => ! empty($data['pin']),
            'message' => ! empty($data['pin']) ? 'إعدادات المتجر اتقفلت بكلمة السر الجديدة.' : 'اتشال قفل الإعدادات.',
        ]);
    }

    private function present(Tenant $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'slug' => $t->slug,
            'status' => $t->status,
            'currency' => $t->currency,
            'timezone' => $t->timezone,
            'contact_name' => $t->contact_name,
            'contact_phone' => $t->contact_phone,
            'notes' => $t->notes,
            'settings_locked' => ! empty($t->settings_pin),
            'features' => \App\Support\Features::enabled($t),
            'subscription' => $t->subscriptionInfo(),
            'created_at' => $this->iso($t->created_at),
        ];
    }

    private function auditable(Tenant $t): array
    {
        return [
            'name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'plan' => $t->plan,
            'subscription_ends_at' => $t->subscription_ends_at?->toDateString(), 'max_branches' => $t->max_branches,
            'contact_name' => $t->contact_name, 'contact_phone' => $t->contact_phone,
            'price' => $t->price, 'billing_months' => $t->billing_months,
        ];
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'store';
        $slug = $base;
        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base . '-' . Str::lower(Str::random(4));
        }

        return $slug;
    }

    private function iso($v): ?string
    {
        return $v ? Carbon::parse($v, 'UTC')->toIso8601String() : null;
    }
}

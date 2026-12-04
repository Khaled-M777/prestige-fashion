<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\CurrentTenant;
use App\Support\SettingsLock;
use App\Support\TenantSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    private function tenant(): Tenant
    {
        return Tenant::findOrFail(app(CurrentTenant::class)->id());
    }

    /** متاح لأي مستخدم مسجّل (الكاشير محتاج بيانات الفاتورة والعملة) */
    public function show(): JsonResponse
    {
        return response()->json(TenantSettings::present($this->tenant()));
    }

    // ---------------- قفل الإعدادات بكلمة سر ----------------

    /** الإعدادات مقفولة؟ والتصريح اللي مع الطلب ساري؟ */
    public function lockStatus(Request $request): JsonResponse
    {
        $tenant = $this->tenant();
        $on = SettingsLock::enabled($tenant);

        // باسورد الإعدادات بيتغيّر من إدارة المنصة بس (مش من المالك)
        return response()->json(['enabled' => $on, 'unlocked' => ! $on || SettingsLock::valid($request, $tenant->id), 'can_change' => false]);
    }

    /** فتح الإعدادات بكلمة السر: بيرجع تصريح لمدة ساعة */
    public function unlock(Request $request): JsonResponse
    {
        $data = $request->validate(['pin' => ['required', 'string', 'max:64']]);
        $tenant = $this->tenant();
        $user = $request->user();
        if (! SettingsLock::enabled($tenant)) {
            return response()->json(SettingsLock::issue($tenant->id, $user->id));
        }

        $key = 'settings-unlock:' . $tenant->id . ':' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['pin' => ['محاولات كتير غلط. استنى ' . RateLimiter::availableIn($key) . ' ثانية.']]);
        }
        if (! Hash::check($data['pin'], $tenant->settings_pin)) {
            RateLimiter::hit($key, 300);
            Audit::log('settings_unlock_failed');
            throw ValidationException::withMessages(['pin' => ['كلمة السر غلط.']]);
        }
        RateLimiter::clear($key);

        return response()->json(SettingsLock::issue($tenant->id, $user->id));
    }

    /**
     * تشغيل / تغيير / إلغاء القفل: للمالك بس.
     * لو فيه كلمة سر لازم الحالية، أو باسوورد حساب المالك (لو نسيها).
     */
    public function setLock(Request $request): JsonResponse
    {
        abort(403, 'باسورد الإعدادات بيتغيّر من إدارة المنصة بس.');
        $user = $request->user();
        abort_unless($user->is_owner, 403, 'قفل الإعدادات للمالك بس.');
        $data = $request->validate([
            'pin' => ['nullable', 'string', 'min:4', 'max:32'],
            'current_pin' => ['nullable', 'string', 'max:64'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);
        $tenant = $this->tenant();
        $key = 'settings-lock:' . $tenant->id . ':' . $user->id;

        if (SettingsLock::enabled($tenant)) {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages(['current_pin' => ['محاولات كتير غلط. استنى ' . RateLimiter::availableIn($key) . ' ثانية.']]);
            }
            $ok = (! empty($data['current_pin']) && Hash::check($data['current_pin'], $tenant->settings_pin))
                || (! empty($data['password']) && Hash::check($data['password'], $user->password));
            if (! $ok) {
                RateLimiter::hit($key, 300);
                throw ValidationException::withMessages(['current_pin' => ['كلمة السر الحالية (أو باسوورد حسابك) غلط.']]);
            }
            RateLimiter::clear($key);
        }

        $tenant->forceFill(['settings_pin' => ! empty($data['pin']) ? Hash::make($data['pin']) : null])->save();
        Audit::log(! empty($data['pin']) ? 'settings_lock_set' : 'settings_lock_removed');

        $on = SettingsLock::enabled($tenant);

        return response()->json(['enabled' => $on] + ($on ? SettingsLock::issue($tenant->id, $user->id) : []));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['sometimes', 'timezone'],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            'settings' => ['sometimes', 'array'],
            'settings.allow_negative_stock' => ['sometimes', 'boolean'],
            'settings.offline_allow_negative' => ['sometimes', 'boolean'],
            'settings.require_customer' => ['sometimes', 'boolean'],
            'settings.customers_per_branch' => ['sometimes', 'boolean'],
            'settings.branch_isolation' => ['sometimes', 'boolean'],
            'settings.employees' => ['sometimes', 'array'],
            'settings.employees.attendance' => ['sometimes', 'boolean'],
            'settings.employees.payroll_expense' => ['sometimes', 'boolean'],
            'settings.low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'settings.store_phone' => ['nullable', 'string', 'max:30'],
            'settings.store_address' => ['nullable', 'string', 'max:255'],
            'settings.tax_number' => ['nullable', 'string', 'max:50'],
            'settings.tax' => ['sometimes', 'array'],
            'settings.tax.enabled' => ['sometimes', 'boolean'],
            'settings.tax.rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'settings.receipt' => ['sometimes', 'array'],
            'settings.receipt.header' => ['sometimes', 'array', 'max:5'],
            'settings.receipt.header.*' => ['string', 'max:60'],
            'settings.receipt.footer' => ['nullable', 'string', 'max:200'],
            'settings.receipt.show_barcode' => ['sometimes', 'boolean'],
            'settings.receipt.paper_width_mm' => ['sometimes', Rule::in([58, 80])],
        ] + self::receiptStyleRules());

        $tenant = $this->tenant();

        if (isset($data['currency']) && $data['currency'] !== $tenant->currency) {
            abort_if(DB::table('sales')->where('tenant_id', $tenant->id)->exists(), 422, 'لا يمكن تغيير العملة بعد وجود مبيعات.');
        }

        $before = TenantSettings::present($tenant);

        $stored = $tenant->settings ?? [];
        if (isset($data['settings'])) {
            $incoming = $data['settings'];
            $stored = array_replace_recursive($stored, $incoming);
            if (isset($incoming['receipt']['header'])) {
                $stored['receipt']['header'] = array_values($incoming['receipt']['header']);
            }
        }

        $tenant->forceFill(array_merge(Arr::only($data, ['name', 'currency', 'timezone', 'locale']), ['settings' => $stored]))->save();

        // أول مرة يتفعّل فصل العملاء: كل عميل قديم بيتربط بفرع أول فاتورة ليه (اللي مالوش فواتير يفضل مشترك)
        $wasSplit = ! empty($before['settings']['customers_per_branch']) || ! empty($before['settings']['branch_isolation']);
        if ((! empty($stored['customers_per_branch']) || ! empty($stored['branch_isolation'])) && ! $wasSplit) {
            $this->assignCustomersToBranches($tenant->id);
        }
        if (! empty($stored['branch_isolation']) && empty($before['settings']['branch_isolation'])) {
            $this->assignCatalogToBranches($tenant->id);
        }
        \App\Support\BranchContext::get()->forget();

        $after = TenantSettings::present($tenant->fresh());
        // اللوجو صورة كبيرة: في سجل العمليات بنكتب إنه اتغير بس
        $mask = function (array $x) {
            if (! empty($x['settings']['receipt']['logo'])) {
                $x['settings']['receipt']['logo'] = 'صورة #' . substr(md5($x['settings']['receipt']['logo']), 0, 8);
            }

            return $x;
        };
        $b = Arr::dot($mask($before));
        $a = Arr::dot($mask($after));
        $changed = array_keys(array_filter($a, fn ($v, $k) => ! array_key_exists($k, $b) || $b[$k] !== $v, ARRAY_FILTER_USE_BOTH)
            + array_filter($b, fn ($v, $k) => ! array_key_exists($k, $a), ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            Audit::log('settings_updated', null, Arr::only($b, $changed), Arr::only($a, $changed));
        }

        return response()->json($after);
    }

    /**
     * أول مرة يتفعّل فصل الفروع: المنتج اللي رصيده كله في فرع واحد بيبقى تبع الفرع ده،
     * والقسم اللي كل منتجاته تبع فرع واحد بيبقى تبعه. الباقي يفضل مشترك (المالك يقدر يحدد فرعه بعدين).
     */
    private function assignCatalogToBranches(int $tenantId): void
    {
        $rows = DB::table('stock_levels as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->where('l.tenant_id', $tenantId)->where('l.quantity', '!=', 0)
            ->selectRaw('v.product_id, l.location_type, l.location_id')->distinct()->get()->groupBy('product_id');
        foreach ($rows as $productId => $locs) {
            if ($locs->count() === 1 && $locs->first()->location_type === 'branch') {
                $b = (int) $locs->first()->location_id;
                DB::table('products')->where('tenant_id', $tenantId)->where('id', $productId)->where('branch_scope', 0)->update(['branch_scope' => $b, 'branch_id' => $b]);
            }
        }
        $cats = DB::table('products')->where('tenant_id', $tenantId)->whereNull('deleted_at')->whereNotNull('category_id')
            ->selectRaw('category_id, min(branch_scope) as lo, max(branch_scope) as hi')->groupBy('category_id')->get();
        foreach ($cats as $c) {
            if ((int) $c->lo === (int) $c->hi && (int) $c->lo > 0) {
                DB::table('categories')->where('tenant_id', $tenantId)->where('id', $c->category_id)->where('branch_scope', 0)
                    ->update(['branch_scope' => (int) $c->lo, 'branch_id' => (int) $c->lo]);
            }
        }
    }

    private function assignCustomersToBranches(int $tenantId): void
    {
        $first = DB::table('sales')->where('tenant_id', $tenantId)->whereNotNull('customer_id')
            ->selectRaw('customer_id, min(id) as sid')->groupBy('customer_id')->pluck('sid', 'customer_id');
        $branchOf = DB::table('sales')->whereIn('id', $first->values())->pluck('branch_id', 'id');
        foreach ($first as $customerId => $saleId) {
            $b = $branchOf[$saleId] ?? null;
            if ($b) {
                DB::table('customers')->where('tenant_id', $tenantId)->where('id', $customerId)->where('branch_scope', 0)
                    ->update(['branch_id' => $b, 'branch_scope' => $b]);
            }
        }
    }

    /** إعدادات شكل الإيصال (مشتركة بين الحفظ والمعاينة) */
    public static function receiptStyleRules(): array
    {
        return [
            'settings.receipt.logo' => ['nullable', 'string', 'max:300000', 'regex:/^data:image\/(png|jpeg);base64,[A-Za-z0-9+\/=]+$/',
                function ($attr, $value, $fail) {
                    if ($value !== null && strlen(base64_decode(substr($value, strpos($value, ',') + 1), true) ?: '') > 200 * 1024) {
                        $fail('اللوجو كبير، لازم يكون أقل من 200 كيلوبايت.');
                    }
                }],
            'settings.receipt.logo_width' => ['sometimes', 'integer', 'min:20', 'max:100'],
            'settings.receipt.show_name' => ['sometimes', 'boolean'],
            'settings.receipt.font_size' => ['sometimes', 'integer', 'min:9', 'max:18'],
            'settings.receipt.title_size' => ['sometimes', 'integer', 'min:10', 'max:32'],
            'settings.receipt.total_size' => ['sometimes', 'integer', 'min:10', 'max:28'],
            'settings.receipt.bold' => ['sometimes', 'boolean'],
            'settings.receipt.print_width' => ['nullable', 'integer', 'min:30', 'max:80'],
            'settings.receipt.offset' => ['sometimes', 'integer', 'min:-30', 'max:30'],
        ];
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\OnlineSetting;
use App\Models\StoreApiKey;
use App\Services\OnlineOrderService;
use App\Support\Audit;
use App\Support\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** إعدادات ربط الموقع (للأونر/اللي معاه settings.manage) */
class OnlineSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        $s = OnlineSetting::current();
        $tenant = app(CurrentTenant::class)->get();

        return response()->json([
            'store_code' => $tenant->slug,
            'api_base' => rtrim(config('app.url'), '/') . '/api/storefront/v1',
            'webhook_url' => $s->webhook_url,
            'webhook_secret' => $s->webhook_secret,
            'stock_branch_ids' => $s->stock_branch_ids,
            'branches' => Branch::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'keys' => StoreApiKey::orderByDesc('id')->get()->map(fn ($k) => [
                'id' => $k->id, 'name' => $k->name, 'prefix' => $k->key_prefix,
                'last_used_at' => $k->last_used_at?->toIso8601String(), 'revoked' => (bool) $k->revoked_at,
                'created_at' => $k->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'webhook_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'stock_branch_ids' => ['sometimes', 'nullable', 'array'],
            'stock_branch_ids.*' => ['integer', Rule::exists('branches', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
        ]);

        if (! empty($data['webhook_url'])) {
            abort_unless(OnlineOrderService::isPublicHttpsUrl($data['webhook_url']), 422,
                'رابط الـ webhook لازم يبدأ بـ https ويكون على موقعك على النت (مش localhost ولا شبكة داخلية).');
        }
        if (array_key_exists('stock_branch_ids', $data) && $data['stock_branch_ids'] !== null) {
            $data['stock_branch_ids'] = array_values(array_unique(array_map('intval', $data['stock_branch_ids']))) ?: null;
        }

        $s = OnlineSetting::current();
        $s->update($data);
        Audit::log('online_settings_updated', null, [], array_intersect_key(['webhook_url' => $s->webhook_url, 'stock_branch_ids' => $s->stock_branch_ids], $data));

        return $this->show();
    }

    /** مفتاح جديد: بيظهر مرة واحدة بس */
    public function createKey(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        abort_if(StoreApiKey::whereNull('revoked_at')->count() >= 5, 422, 'الحد الأقصى 5 مفاتيح شغالة. الغي مفتاح قديم الأول.');

        [$key, $plain] = StoreApiKey::generate($data['name'], $request->user()->id);
        Audit::log('store_key_created', $key);

        return response()->json(['id' => $key->id, 'name' => $key->name, 'key' => $plain], 201);
    }

    public function revokeKey(string $id): JsonResponse
    {
        $key = StoreApiKey::findOrFail($id);
        $key->update(['revoked_at' => now()]);
        Audit::log('store_key_revoked', $key);

        return response()->json(['message' => 'تم إلغاء المفتاح. أي موقع بيستخدمه هيتوقف.']);
    }

    public function rotateSecret(): JsonResponse
    {
        OnlineSetting::current()->update(['webhook_secret' => 'whsec_' . Str::random(40)]);
        Audit::log('online_settings_updated', null, [], ['webhook_secret' => 'اتغيّر']);

        return $this->show();
    }

    /** إرسال رسالة تجربة للـ webhook */
    public function testWebhook(): JsonResponse
    {
        $s = OnlineSetting::current();
        abort_unless($s->webhook_url, 422, 'اكتب رابط الـ webhook الأول.');
        $target = OnlineOrderService::publicTarget($s->webhook_url);
        abort_unless($target !== null, 422, 'رابط الـ webhook غير مسموح.');

        $body = json_encode(['event' => 'ping', 'sent_at' => now()->toIso8601String()]);
        try {
            $res = OnlineOrderService::pinnedHttp($target)->withHeaders([
                'X-POS-Signature' => 'sha256=' . hash_hmac('sha256', $body, (string) $s->webhook_secret),
                'X-POS-Event' => 'ping',
            ])->withBody($body, 'application/json')->post($s->webhook_url);

            return response()->json(['ok' => $res->successful(), 'status' => $res->status()]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'status' => 0, 'error' => mb_substr($e->getMessage(), 0, 120)]);
        }
    }
}

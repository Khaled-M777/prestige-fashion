<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformPayment;
use App\Models\Tenant;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * فلوس المنصة: المدفوعات اللي جاتلك من المتاجر، إيرادك بالشهر، ومين مستحق عليه تجديد.
 */
class BillingController extends Controller
{
    public const METHODS = ['cash', 'transfer', 'instapay', 'wallet', 'card', 'other'];

    private const TZ = 'Africa/Cairo';

    /** قواعد بيانات الدفعة. مع prefix (جوه طلب التجديد) بتبقى مطلوبة بس لو الدفعة اتبعتت */
    public static function paymentRules(string $prefix = ''): array
    {
        $req = $prefix ? 'required_with:' . rtrim($prefix, '.') : 'required';

        return [
            $prefix . 'amount' => [$req, 'numeric', 'min:0.01', 'max:10000000'],
            $prefix . 'method' => [$req, Rule::in(self::METHODS)],
            $prefix . 'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:' . now(self::TZ)->addDay()->toDateString()],
            $prefix . 'reference' => ['nullable', 'string', 'max:100'],
            $prefix . 'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * فترة بالأيام (شاملة الطرفين). بنقارن بـ "أقل من اليوم اللي بعده" بدل between
     * عشان تشتغل صح لو التاريخ متخزن "2026-10-12 00:00:00" (زي SQLite في الاختبارات).
     */
    private static function between($query, string $from, string $to)
    {
        $next = Carbon::parse($to)->addDay()->toDateString();

        return $query->where('paid_on', '>=', $from)->where('paid_on', '<', $next);
    }

    public static function record(Tenant $tenant, array $p, ?int $userId, ?int $months = null, ?Carbon $from = null, ?Carbon $to = null): PlatformPayment
    {
        return PlatformPayment::create([
            'tenant_id' => $tenant->id,
            'amount' => Money::fmt(Money::cents($p['amount'])),
            'method' => $p['method'],
            'paid_on' => $p['paid_on'] ?? now(self::TZ)->toDateString(),
            'months' => $months,
            'period_from' => $from?->toDateString(),
            'period_to' => $to?->toDateString(),
            'reference' => $p['reference'] ?? null,
            'note' => $p['note'] ?? null,
            'created_by' => $userId,
        ]);
    }

    /** دفعة من غير تجديد (قسط، فلوس متأخرة، إعداد/تركيب...) */
    public function store(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate(self::paymentRules());

        $p = self::record($tenant, $data, $request->user()->id);

        return response()->json($this->present($p->load('tenant')), 201);
    }

    public function destroy(string $id): JsonResponse
    {
        PlatformPayment::findOrFail($id)->delete();

        return response()->json(['message' => 'تم حذف الدفعة.']);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'tenant_id' => ['nullable', 'integer'],
            'method' => ['nullable', Rule::in(self::METHODS)],
        ]);

        $now = now(self::TZ);
        $from = $data['from'] ?? $now->copy()->startOfYear()->toDateString();
        $to = $data['to'] ?? $now->toDateString();
        abort_if($to < $from, 422, 'تاريخ النهاية لازم يكون بعد البداية.');

        $q = self::between(PlatformPayment::with('tenant:id,name'), $from, $to);
        foreach (['tenant_id', 'method'] as $f) {
            if (! empty($data[$f])) {
                $q->where($f, $data[$f]);
            }
        }
        $rows = $q->orderByDesc('paid_on')->orderByDesc('id')->limit(1000)->get();

        $byMethod = $rows->groupBy('method')->map(fn ($g) => Money::fmt($g->sum(fn ($p) => Money::cents($p->amount))));

        return response()->json([
            'from' => $from, 'to' => $to,
            'total' => Money::fmt($rows->sum(fn ($p) => Money::cents($p->amount))),
            'count' => $rows->count(),
            'by_method' => $byMethod,
            'data' => $rows->map(fn ($p) => $this->present($p))->values(),
        ]);
    }

    public function summary(): JsonResponse
    {
        $now = now(self::TZ);
        $sum = fn (string $from, string $to) => Money::fmt(Money::cents(
            self::between(DB::table('platform_payments'), $from, $to)->sum('amount')
        ));

        $monthStart = $now->copy()->startOfMonth();
        $lastMonth = $monthStart->copy()->subMonth();

        // آخر 12 شهر
        $start = $monthStart->copy()->subMonths(11);
        $raw = DB::table('platform_payments')->where('paid_on', '>=', $start->toDateString())
            ->get(['paid_on', 'amount'])
            ->groupBy(fn ($r) => substr((string) $r->paid_on, 0, 7))
            ->map(fn ($g) => $g->sum(fn ($r) => Money::cents($r->amount)));
        $months = [];
        for ($m = $start->copy(); $m->lte($monthStart); $m->addMonth()) {
            $k = $m->format('Y-m');
            $months[] = ['month' => $k, 'total' => Money::fmt((int) ($raw[$k] ?? 0))];
        }

        // المستحق: اللي قرّب يخلص أو انتهى (ومش موقوف)
        $due = Tenant::query()->whereNotNull('subscription_ends_at')->where('status', 'active')->get()
            ->filter(fn (Tenant $t) => in_array($t->subscriptionState(), ['expiring', 'grace', 'expired'], true))
            ->sortBy(fn (Tenant $t) => $t->daysLeft())
            ->map(function (Tenant $t) {
                $owner = DB::table('users')->where('tenant_id', $t->id)->where('is_owner', true)->whereNull('deleted_at')->orderBy('id')->first(['name', 'phone']);

                return [
                    'id' => $t->id, 'name' => $t->name,
                    'phone' => $t->contact_phone ?: $owner?->phone,
                    'contact' => $t->contact_name ?: $owner?->name,
                    'subscription' => $t->subscriptionInfo(),
                ];
            })->values();

        $expected = $due->sum(fn ($d) => Money::cents($d['subscription']['price'] ?? 0));

        // الإيراد المتكرر المتوقع شهرياً من المتاجر الشغالة (السعر ÷ شهور الفترة)
        $mrr = Tenant::query()->where('status', 'active')->whereNotNull('price')->get()
            ->filter(fn (Tenant $t) => $t->isActive())
            ->sum(fn (Tenant $t) => intdiv(Money::cents($t->price), max(1, (int) ($t->billing_months ?: 1))));

        return response()->json([
            'this_month' => $sum($monthStart->toDateString(), $now->toDateString()),
            'last_month' => $sum($lastMonth->toDateString(), $lastMonth->copy()->endOfMonth()->toDateString()),
            'this_year' => $sum($now->copy()->startOfYear()->toDateString(), $now->toDateString()),
            'all_time' => Money::fmt(Money::cents(DB::table('platform_payments')->sum('amount'))),
            'monthly_recurring' => Money::fmt($mrr),
            'months' => $months,
            'due' => $due,
            'due_expected' => Money::fmt($expected),
            'without_price' => Tenant::query()->whereNull('price')->count(),
        ]);
    }

    private function present(PlatformPayment $p): array
    {
        return [
            'id' => $p->id,
            'tenant' => $p->tenant ? ['id' => $p->tenant->id, 'name' => $p->tenant->name] : null,
            'amount' => $p->amount,
            'method' => $p->method,
            'paid_on' => $p->paid_on?->toDateString(),
            'months' => $p->months,
            'period_from' => $p->period_from?->toDateString(),
            'period_to' => $p->period_to?->toDateString(),
            'reference' => $p->reference,
            'note' => $p->note,
        ];
    }
}

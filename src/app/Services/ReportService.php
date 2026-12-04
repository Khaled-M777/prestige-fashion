<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Support\LocationAccess;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * كل حسابات التقارير. القواعد:
 *  - التواريخ بتتفسر بتوقيت العميل (tenant.timezone) وبتتحول لـ UTC للاستعلام
 *  - المبيعات الملغاة مش بتتحسب، والمرتجعات بتتحسب في يوم حصولها
 *  - الأرقام بالقروش (أعداد صحيحة)
 *  - التكلفة والربح للي عنده reports.financial بس
 */
class ReportService
{
    public const MAX_DAYS = 366;

    public function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    public function timezone(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
    }

    /** @return array{0:Carbon,1:Carbon} بداية ونهاية (حصرية) بتوقيت UTC */
    public function window(string $from, string $to): array
    {
        $tz = $this->timezone();
        $start = Carbon::parse($from, $tz)->startOfDay();
        $end = Carbon::parse($to, $tz)->startOfDay()->addDay();

        abort_if($end->lte($start), 422, 'تاريخ النهاية لازم يكون بعد أو يساوي تاريخ البداية.');
        abort_if($start->diffInDays($end) > self::MAX_DAYS, 422, 'الفترة أطول من المسموح (سنة كحد أقصى).');

        return [$start->copy()->utc(), $end->copy()->utc()];
    }

    /** الفروع المسموح للمستخدم يشوف تقاريرها (أو فرع محدد بشرط يكون مسموح) */
    public function branchIds(User $user, ?int $branchId): array
    {
        $all = Branch::withTrashed()->pluck('id')->all();

        $allowed = ($user->is_owner || $user->can('sales.view_all_branches'))
            ? $all
            : array_values(array_intersect($all, LocationAccess::ids($user)['branch']));

        if ($branchId) {
            abort_unless(in_array($branchId, $allowed, true), 403, 'ليس لديك صلاحية على تقارير هذا الفرع.');

            return [$branchId];
        }

        return $allowed ?: [0];
    }

    public function financial(User $user): bool
    {
        return $user->is_owner || $user->can('reports.financial');
    }

    /** @return array{sales:Collection,cogs:Collection,returns:Collection,returnCogs:Collection} */
    public function raw(array $branchIds, Carbon $start, Carbon $end): array
    {
        $tid = $this->tenantId();
        $from = $start->toDateTimeString();
        $to = $end->toDateTimeString();

        $sales = DB::table('sales')
            ->where('tenant_id', $tid)->where('status', 'completed')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereIn('branch_id', $branchIds)
            ->get(['id', 'branch_id', 'user_id', 'created_at', 'subtotal', 'discount_total', 'total']);

        $cogs = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.tenant_id', $tid)->where('s.status', 'completed')
            ->where('s.created_at', '>=', $from)->where('s.created_at', '<', $to)
            ->whereIn('s.branch_id', $branchIds)
            ->groupBy('s.id')
            ->selectRaw('s.id as sale_id, sum(coalesce(si.unit_cost, 0) * si.quantity) as cogs, sum(case when si.unit_cost is null then 1 else 0 end) as no_cost')
            ->get()->keyBy('sale_id');

        $returns = DB::table('sale_returns')
            ->where('tenant_id', $tid)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereIn('branch_id', $branchIds)
            ->get(['id', 'branch_id', 'user_id', 'created_at', 'refund_total', 'refund_method']);

        $returnCogs = DB::table('sale_return_items as ri')
            ->join('sale_returns as r', 'r.id', '=', 'ri.return_id')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->where('r.tenant_id', $tid)
            ->where('r.created_at', '>=', $from)->where('r.created_at', '<', $to)
            ->whereIn('r.branch_id', $branchIds)
            ->groupBy('r.id')
            ->selectRaw('r.id as return_id, sum(coalesce(si.unit_cost, 0) * ri.quantity) as cogs')
            ->get()->keyBy('return_id');

        return compact('sales', 'cogs', 'returns', 'returnCogs');
    }

    /**
     * تجميع المبيعات حسب day | branch | cashier
     * @return array{rows:array,totals:array}
     */
    public function grouped(array $raw, string $groupBy, bool $financial, string $fromDate, string $toDate): array
    {
        $tz = $this->timezone();
        $keyOf = fn ($row) => match ($groupBy) {
            'branch' => (string) $row->branch_id,
            'cashier' => (string) $row->user_id,
            default => Carbon::parse($row->created_at, 'UTC')->setTimezone($tz)->toDateString(),
        };

        $blank = fn () => ['invoices' => 0, 'subtotal' => 0, 'discount' => 0, 'sales' => 0, 'returns' => 0, 'cogs' => 0, 'no_cost_lines' => 0];
        $buckets = [];

        if ($groupBy === 'day') {
            for ($d = Carbon::parse($fromDate, $tz); $d->toDateString() <= $toDate; $d->addDay()) {
                $buckets[$d->toDateString()] = $blank();
            }
        }

        foreach ($raw['sales'] as $s) {
            $b = &$buckets[$keyOf($s)];
            $b ??= $blank();
            $b['invoices']++;
            $b['subtotal'] += Money::cents($s->subtotal);
            $b['discount'] += Money::cents($s->discount_total);
            $b['sales'] += Money::cents($s->total);
            $b['cogs'] += Money::cents($raw['cogs'][$s->id]->cogs ?? 0);
            $b['no_cost_lines'] += (int) ($raw['cogs'][$s->id]->no_cost ?? 0);
            unset($b);
        }

        foreach ($raw['returns'] as $r) {
            $b = &$buckets[$keyOf($r)];
            $b ??= $blank();
            $b['returns'] += Money::cents($r->refund_total);
            $b['cogs'] -= Money::cents($raw['returnCogs'][$r->id]->cogs ?? 0);
            unset($b);
        }

        $labels = match ($groupBy) {
            'branch' => Branch::withTrashed()->pluck('name', 'id')->all(),
            'cashier' => User::withTrashed()->pluck('name', 'id')->all(),
            default => [],
        };

        if ($groupBy === 'day') {
            ksort($buckets);
        } else {
            uasort($buckets, fn ($a, $b) => $b['sales'] <=> $a['sales']);
        }

        $total = $blank();
        $rows = [];
        foreach ($buckets as $key => $b) {
            foreach ($b as $k => $v) {
                $total[$k] += $v;
            }
            $rows[] = $this->present((string) $key, $labels[$key] ?? (string) $key, $b, $financial);
        }

        return ['rows' => $rows, 'totals' => $this->present('total', 'total', $total, $financial)];
    }

    private function present(string $key, string $label, array $b, bool $financial): array
    {
        $net = $b['sales'] - $b['returns'];
        $row = [
            'key' => $key,
            'label' => $label,
            'invoices' => $b['invoices'],
            'subtotal' => Money::fmt($b['subtotal']),
            'discount' => Money::fmt($b['discount']),
            'sales' => Money::fmt($b['sales']),
            'returns' => Money::fmt($b['returns']),
            'net' => Money::fmt($net),
        ];

        if ($financial) {
            $row['cogs'] = Money::fmt($b['cogs']);
            $row['profit'] = Money::fmt($net - $b['cogs']);
            $row['lines_without_cost'] = $b['no_cost_lines'];
        }

        return $row;
    }
}

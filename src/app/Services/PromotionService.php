<?php

namespace App\Services;

use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * محرك العروض (نفس الحساب في الكاشير والموقع).
 *
 * القواعد:
 *  - كل قطعة عليها عرض واحد بس من عروض المنتجات (خصم منتج/قسم أو اشتري X وخد Y أو باكدج): الأحسن للعميل.
 *  - الباكدج: لو كل منتجات الطقم موجودة في السلة (قطعة من كل منتج) الطقم كله عليه الخصم، وبيكسب لو خصمه أكبر
 *    من مجموع العروض اللي كانت هتتطبق على نفس القطع.
 *  - خصم واحد بس على الفاتورة (الأحسن)، بيتحسب بعد خصومات المنتجات.
 *  - الشحن المجاني (للموقع) لوحده ومش بيتعارض مع حاجة.
 *  - الكوبون بيفتح العرض اللي عليه، وبيتنافس مع العروض التلقائية بنفس القاعدة (الأحسن يكسب).
 *
 * كل الفلوس هنا بالقرش (أرقام صحيحة).
 */
class PromotionService
{
    /**
     * @param array $lines [['key'=>mixed,'variant_id'=>int,'product_id'=>int,'category_id'=>?int,'unit_price'=>int(cents),'quantity'=>int]]
     * @param array $ctx   ['channel'=>'pos'|'online', 'branch_id'=>?int, 'code'=>?string, 'customer_key'=>?string, 'exclude'=>['sale_id'=>..]]
     * @return array{lines: array<string,int>, order_discount:int, free_shipping:bool, applied: array, coupon: ?array, subtotal:int, discount:int}
     */
    public function evaluate(array $lines, array $ctx): array
    {
        $channel = $ctx['channel'] ?? 'pos';
        $code = isset($ctx['code']) ? strtoupper(trim((string) $ctx['code'])) : '';
        $customerKey = $ctx['customer_key'] ?? null;

        $subtotal = 0;
        foreach ($lines as $l) {
            $subtotal += $l['unit_price'] * $l['quantity'];
        }

        $coupon = null;
        $promos = $this->candidates($channel, $ctx['branch_id'] ?? null);
        if ($code !== '') {
            [$couponPromo, $coupon] = $this->checkCoupon($code, $channel, $ctx['branch_id'] ?? null, $customerKey);
            if ($couponPromo) {
                $promos->push($couponPromo);
            }
        }
        // العروض التلقائية اللي خلص عددها أو العميل استخدمها قبل كده
        $promos = $promos->filter(fn (Promotion $p) => $p->code !== null || $this->hasRoom($p, $customerKey))->values();

        // ---------- عروض المنتجات: كل قطعة لوحدها ----------
        $units = [];
        foreach ($lines as $i => $l) {
            for ($q = 0; $q < $l['quantity']; $q++) {
                $units[] = ['line' => $i, 'price' => (int) $l['unit_price'], 'product_id' => $l['product_id'], 'category_id' => $l['category_id'] ?? null];
            }
        }
        $best = array_fill(0, count($units), ['amount' => 0, 'promo' => null]);

        foreach ($promos as $p) {
            if (! in_array($p->type, ['item_discount', 'bxgy'], true)) {
                continue;
            }
            $eligible = array_keys(array_filter($units, fn ($u) => $this->matches($p, $u)));
            if (! $eligible) {
                continue;
            }
            $amounts = $p->type === 'item_discount' ? $this->itemDiscount($p, $units, $eligible) : $this->bxgy($p, $units, $eligible);
            foreach ($amounts as $idx => $amount) {
                if ($amount > $best[$idx]['amount']) {
                    $best[$idx] = ['amount' => $amount, 'promo' => $p];
                }
            }
        }

        // ---------- الباكدج: الطقم كامل بيتنافس مع مجموع عروض قطعه ----------
        $claimed = [];
        foreach ($promos as $p) {
            if ($p->type !== 'bundle' || count($p->product_ids ?? []) < 2) {
                continue;
            }
            foreach ($this->bundleSets($p, $units, $claimed) as $set) {
                $total = array_sum(array_map(fn ($i) => $units[$i]['price'], $set));
                $disc = $this->bundleDiscount($p, $total);
                $current = array_sum(array_map(fn ($i) => $best[$i]['amount'], $set));
                if ($disc <= $current) {
                    continue;
                }
                $shares = $this->allocate(array_combine($set, array_map(fn ($i) => $units[$i]['price'], $set)), $disc);
                foreach ($set as $i) {
                    $best[$i] = ['amount' => $shares[$i], 'promo' => $p];
                    $claimed[$i] = true;
                }
            }
        }

        $lineDisc = array_fill_keys(array_keys($lines), 0);
        $applied = [];
        foreach ($best as $idx => $b) {
            if (! $b['promo']) {
                continue;
            }
            $lineDisc[$units[$idx]['line']] += $b['amount'];
            $applied[$b['promo']->id] = ($applied[$b['promo']->id] ?? 0) + $b['amount'];
        }
        $itemTotal = array_sum($lineDisc);
        $afterItems = $subtotal - $itemTotal;

        // ---------- خصم الفاتورة: واحد بس (الأحسن) ----------
        $orderDiscount = 0;
        $orderPromo = null;
        foreach ($promos as $p) {
            if ($p->type !== 'order_discount' || ! $this->meetsMin($p, $afterItems)) {
                continue;
            }
            $amount = $p->value_type === 'percent'
                ? (int) round($afterItems * min(100, (float) $p->value) / 100)
                : Money::cents($p->value);
            if ($p->max_discount !== null) {
                $amount = min($amount, Money::cents($p->max_discount));
            }
            $amount = max(0, min($amount, $afterItems));
            if ($amount > $orderDiscount) {
                $orderDiscount = $amount;
                $orderPromo = $p;
            }
        }
        if ($orderPromo) {
            $applied[$orderPromo->id] = ($applied[$orderPromo->id] ?? 0) + $orderDiscount;
        }

        // ---------- الشحن المجاني (الموقع) ----------
        $freeShipping = null;
        if ($channel === 'online') {
            foreach ($promos as $p) {
                if ($p->type === 'free_shipping' && $this->meetsMin($p, $afterItems - $orderDiscount)) {
                    $freeShipping = $p;
                    break;
                }
            }
            if ($freeShipping) {
                $applied[$freeShipping->id] = $applied[$freeShipping->id] ?? 0;
            }
        }

        $byId = $promos->keyBy('id');
        $appliedList = [];
        foreach ($applied as $id => $amount) {
            $p = $byId[$id];
            $appliedList[] = ['id' => $p->id, 'name' => $p->label ?: $p->name, 'type' => $p->type, 'code' => $p->code, 'amount' => $amount];
        }

        if ($coupon && $coupon['valid']) {
            $won = collect($appliedList)->firstWhere('code', $code);
            if (! $won) {
                $coupon['message'] = $this->couponMissMessage($byId->firstWhere('code', $code), $afterItems);
                $coupon['applied'] = false;
            } else {
                $coupon['applied'] = true;
                $coupon['message'] = 'الكوبون اتطبق.';
            }
        }

        return [
            'lines' => $lineDisc,
            'order_discount' => $orderDiscount,
            'free_shipping' => (bool) $freeShipping,
            'applied' => $appliedList,
            'coupon' => $coupon,
            'subtotal' => $subtotal,
            'discount' => $itemTotal + $orderDiscount,
        ];
    }

    /** خصم الفاتورة بيتوزع على الأصناف بالنسبة (عشان المرتجع يرجّع المبلغ الصح) */
    public function allocate(array $lineNet, int $amount): array
    {
        $out = array_fill_keys(array_keys($lineNet), 0);
        $total = array_sum($lineNet);
        if ($amount <= 0 || $total <= 0) {
            return $out;
        }
        $left = $amount;
        $keys = array_keys(array_filter($lineNet, fn ($v) => $v > 0));
        $last = end($keys);
        foreach ($keys as $k) {
            $share = $k === $last ? $left : min($lineNet[$k], intdiv($amount * $lineNet[$k], $total));
            $out[$k] = $share;
            $left -= $share;
        }

        return $out;
    }

    /** بيسجّل استخدام العروض (جوه نفس الـ transaction بتاع البيع/الطلب) ويتأكد إن الحدود لسه مسموحة */
    public function redeem(array $applied, array $ref, ?string $customerKey): void
    {
        foreach ($applied as $a) {
            $p = Promotion::whereKey($a['id'])->lockForUpdate()->first();
            if (! $p) {
                continue;
            }
            if ($p->usage_limit !== null) {
                abort_if($p->redemptions()->count() >= $p->usage_limit, 422, "العرض «{$p->name}» خلص عدد مرات استخدامه.");
            }
            if ($p->per_customer_limit !== null && $customerKey) {
                abort_if($p->redemptions()->where('customer_key', $customerKey)->count() >= $p->per_customer_limit, 422, "العميل استخدم العرض «{$p->name}» قبل كده.");
            }
            PromotionRedemption::create($ref + [
                'promotion_id' => $p->id,
                'customer_key' => $customerKey,
                'code' => $p->code,
                'amount' => Money::fmt($a['amount']),
                'created_at' => now(),
            ]);
        }
    }

    public function release(array $ref): void
    {
        PromotionRedemption::where($ref)->delete();
    }

    /** العروض التلقائية الشغالة دلوقتي (للعرض في الموقع) */
    public function activeAuto(string $channel, ?int $branchId = null): Collection
    {
        return $this->candidates($channel, $branchId)->filter(fn (Promotion $p) => $this->hasRoom($p, null))->values();
    }

    // ===================== داخلي =====================

    private function candidates(string $channel, ?int $branchId): Collection
    {
        if (! \App\Support\Features::current('promotions')) {
            return collect(); // العروض مقفولة في باقة المحل
        }
        $now = now();

        return Promotion::query()
            ->where('is_active', true)
            ->whereNull('code')
            ->where($channel === 'online' ? 'channel_online' : 'channel_pos', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->get()
            ->filter(fn (Promotion $p) => $channel !== 'pos' || ! $p->branch_ids || ($branchId && in_array($branchId, $p->branch_ids)))
            ->values();
    }

    /** @return array{0:?Promotion,1:array} */
    private function checkCoupon(string $code, string $channel, ?int $branchId, ?string $customerKey): array
    {
        $p = \App\Support\Features::current('promotions') ? Promotion::where('code', $code)->first() : null;
        $bad = fn ($m) => [null, ['code' => $code, 'valid' => false, 'applied' => false, 'message' => $m]];
        if (! $p || ! $p->is_active) {
            return $bad('الكود ده مش موجود.');
        }
        if ($p->starts_at && $p->starts_at->isFuture()) {
            return $bad('الكود ده لسه مابدأش.');
        }
        if ($p->ends_at && $p->ends_at->isPast()) {
            return $bad('الكود ده انتهى.');
        }
        if (! ($channel === 'online' ? $p->channel_online : $p->channel_pos)) {
            return $bad($channel === 'online' ? 'الكود ده للفروع بس.' : 'الكود ده للموقع بس.');
        }
        if ($channel === 'pos' && $p->branch_ids && ! in_array($branchId, $p->branch_ids)) {
            return $bad('الكود ده مش شغال في الفرع ده.');
        }
        if ($p->usage_limit !== null && $p->redemptions()->count() >= $p->usage_limit) {
            return $bad('الكود ده خلص.');
        }
        if ($p->per_customer_limit !== null && $customerKey && $p->redemptions()->where('customer_key', $customerKey)->count() >= $p->per_customer_limit) {
            return $bad('الكود ده اتستخدم قبل كده.');
        }

        return [$p, ['code' => $code, 'valid' => true, 'applied' => false, 'message' => '']];
    }

    private function couponMissMessage(?Promotion $p, int $afterItems): string
    {
        if ($p && $p->min_subtotal !== null && $afterItems < Money::cents($p->min_subtotal)) {
            return 'الكود ده لطلبات فوق ' . Money::fmt(Money::cents($p->min_subtotal)) . ' ج.م';
        }
        if ($p && $p->type === 'bundle') {
            return 'الكود ده لطقم: لازم كل منتجاته تبقى في السلة.';
        }
        if ($p && in_array($p->type, ['item_discount', 'bxgy'], true)) {
            return 'الكود ده مش على المنتجات اللي في السلة، أو فيه عرض أحسن متطبق عليها.';
        }

        return 'فيه عرض أحسن متطبق على الطلب.';
    }

    private function hasRoom(Promotion $p, ?string $customerKey): bool
    {
        if ($p->usage_limit !== null && $p->redemptions()->count() >= $p->usage_limit) {
            return false;
        }
        if ($p->per_customer_limit !== null && $customerKey && $p->redemptions()->where('customer_key', $customerKey)->count() >= $p->per_customer_limit) {
            return false;
        }

        return true;
    }

    private function matches(Promotion $p, array $unit): bool
    {
        return match ($p->scope) {
            'categories' => $unit['category_id'] !== null && in_array($unit['category_id'], $p->category_ids ?? []),
            'products' => in_array($unit['product_id'], $p->product_ids ?? []),
            default => true,
        };
    }

    private function meetsMin(Promotion $p, int $amount): bool
    {
        return $p->min_subtotal === null || $amount >= Money::cents($p->min_subtotal);
    }

    /** @return array<int,int> رقم القطعة => الخصم */
    private function itemDiscount(Promotion $p, array $units, array $eligible): array
    {
        // لو فيه حد أدنى للمشتريات: بيتحسب على إجمالي المنتجات اللي عليها العرض
        if ($p->min_subtotal !== null) {
            $sum = array_sum(array_map(fn ($i) => $units[$i]['price'], $eligible));
            if ($sum < Money::cents($p->min_subtotal)) {
                return [];
            }
        }
        $out = [];
        foreach ($eligible as $i) {
            $price = $units[$i]['price'];
            $out[$i] = $p->value_type === 'percent'
                ? (int) round($price * min(100, (float) $p->value) / 100)
                : min($price, Money::cents($p->value));
        }

        return $out;
    }

    /**
     * أطقم الباكدج الكاملة في السلة: كل طقم = قطعة من كل منتج (الأغلى الأول)، والقطع اللي اتاخدت في طقم تاني مابتتكررش.
     * @return array<int, int[]> كل طقم = أرقام قطعه
     */
    private function bundleSets(Promotion $p, array $units, array $claimed): array
    {
        $pools = [];
        foreach (array_values(array_unique(array_map('intval', $p->product_ids))) as $pid) {
            $idx = array_keys(array_filter($units, fn ($u, $i) => (int) $u['product_id'] === $pid && empty($claimed[$i]), ARRAY_FILTER_USE_BOTH));
            usort($idx, fn ($a, $b) => $units[$b]['price'] <=> $units[$a]['price'] ?: $a <=> $b);
            $pools[] = $idx;
        }
        $n = min(array_map('count', $pools));
        $sets = [];
        for ($k = 0; $k < $n; $k++) {
            $sets[] = array_map(fn ($pool) => $pool[$k], $pools);
        }

        return $sets;
    }

    /** خصم الطقم: نسبة من سعره، أو مبلغ ثابت، أو سعر ثابت للطقم كله */
    private function bundleDiscount(Promotion $p, int $total): int
    {
        $amount = match ($p->value_type) {
            'percent' => (int) round($total * min(100, (float) $p->value) / 100),
            'price' => $total - Money::cents($p->value),
            default => Money::cents($p->value),
        };

        return max(0, min($amount, $total));
    }

    /** اشتري X وخد Y: القطع بتترتب من الأغلى، وفي كل مجموعة (X+Y) أرخص Y قطع عليهم الخصم */
    private function bxgy(Promotion $p, array $units, array $eligible): array
    {
        $buy = max(1, (int) $p->buy_qty);
        $get = max(1, (int) $p->get_qty);
        $pct = min(100, max(1, (int) ($p->get_percent ?? 100)));
        usort($eligible, fn ($a, $b) => $units[$b]['price'] <=> $units[$a]['price'] ?: $a <=> $b);
        $out = [];
        foreach (array_chunk($eligible, $buy + $get) as $group) {
            if (count($group) < $buy + $get) {
                break;
            }
            foreach (array_slice($group, $buy) as $i) {
                $out[$i] = (int) round($units[$i]['price'] * $pct / 100);
            }
        }

        return $out;
    }
}

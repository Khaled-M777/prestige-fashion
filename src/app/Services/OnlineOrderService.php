<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\OnlineOrder;
use App\Models\OnlineSetting;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\StockLocation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * طلبات الأونلاين: المتاح للبيع أونلاين، استقبال الطلب من الموقع، ودورة حياته.
 *
 * المخزون: الطلب الجديد/المؤكد "بيحجز" الكمية (بتتخصم من المتاح للموقع بس)،
 * والخصم الفعلي من مخزون الفرع بيحصل لما الطلب يتشحن من الفرع اللي اتحدد.
 */
class OnlineOrderService
{
    public function __construct(private StockService $stock, private PromotionService $promotions)
    {
    }

    /** مفتاح العميل للعروض اللي ليها حد لكل عميل (رقم الموبايل) */
    public static function phoneKey(?string $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone);

        return strlen($d) >= 10 ? 'phone:' . substr($d, -10) : null;
    }

    /** العروض على سلة الموقع (للعرض قبل الطلب) — نفس الحساب اللي بيحصل وقت إنشاء الطلب */
    public function priceCart(array $items, ?string $code, ?string $phone): array
    {
        $ids = array_filter(array_map(fn ($i) => (int) ($i['variant_id'] ?? 0), $items));
        $variants = ProductVariant::with('product')->whereIn('id', $ids ?: [0])->where('is_active', true)
            ->whereHas('product', fn ($p) => $p->where('is_active', true))->get()->keyBy('id');
        $lines = [];
        foreach ($items as $it) {
            $v = $variants->get((int) ($it['variant_id'] ?? 0));
            if (! $v) {
                continue;
            }
            $key = $v->id;
            if (isset($lines[$key])) {
                $lines[$key]['quantity'] += (int) $it['quantity'];
                continue;
            }
            $lines[$key] = ['variant_id' => $v->id, 'product_id' => $v->product_id, 'category_id' => $v->product?->category_id,
                'unit_price' => Money::cents($v->effectiveSalePrice($v->product)), 'quantity' => (int) $it['quantity']];
        }
        $r = $this->promotions->evaluate($lines, ['channel' => 'online', 'code' => $code, 'customer_key' => self::phoneKey($phone)]);
        $net = [];
        foreach ($lines as $k => $l) {
            $net[$k] = $l['unit_price'] * $l['quantity'] - $r['lines'][$k];
        }
        $shares = $this->promotions->allocate($net, $r['order_discount']);

        return [$lines, $r, $shares];
    }

    private function tenantId(): int
    {
        return app(CurrentTenant::class)->id();
    }

    /** الفروع اللي مخزونها بيتعرض في الموقع */
    public function stockBranchIds(): array
    {
        $active = Branch::where('is_active', true)->pluck('id')->all();
        $chosen = OnlineSetting::current()->stock_branch_ids;

        return $chosen ? array_values(array_intersect($active, array_map('intval', $chosen))) : $active;
    }

    /** المتاح للموقع لكل صنف = رصيد فروع الأونلاين − المحجوز في طلبات لسه ماتشحنتش */
    public function available(?array $variantIds = null): Collection
    {
        $tid = $this->tenantId();
        $branches = $this->stockBranchIds() ?: [0];

        $stock = DB::table('stock_levels')->where('tenant_id', $tid)
            ->where('location_type', StockLocation::BRANCH)->whereIn('location_id', $branches)
            ->when($variantIds !== null, fn ($q) => $q->whereIn('variant_id', $variantIds ?: [0]))
            ->groupBy('variant_id')->selectRaw('variant_id, SUM(quantity) as q')->pluck('q', 'variant_id');

        $reserved = DB::table('online_order_items')
            ->join('online_orders', 'online_orders.id', '=', 'online_order_items.online_order_id')
            ->where('online_orders.tenant_id', $tid)->whereIn('online_orders.status', OnlineOrder::RESERVING)
            ->when($variantIds !== null, fn ($q) => $q->whereIn('online_order_items.variant_id', $variantIds ?: [0]))
            ->groupBy('online_order_items.variant_id')
            ->selectRaw('online_order_items.variant_id, SUM(online_order_items.quantity) as q')->pluck('q', 'variant_id');

        $ids = $variantIds ?? $stock->keys()->merge($reserved->keys())->unique()->all();

        return collect($ids)->mapWithKeys(fn ($id) => [(int) $id => max(0, (int) ($stock[$id] ?? 0) - (int) ($reserved[$id] ?? 0))]);
    }

    /** رصيد كل فرع لأصناف معينة (عشان الموظف يختار الفرع اللي هيجهز الطلب) */
    public function branchStock(array $variantIds): array
    {
        $rows = DB::table('stock_levels')->where('tenant_id', $this->tenantId())
            ->where('location_type', StockLocation::BRANCH)->whereIn('variant_id', $variantIds ?: [0])
            ->get(['location_id', 'variant_id', 'quantity']);

        $out = [];
        foreach ($rows as $r) {
            $out[$r->location_id][$r->variant_id] = (int) $r->quantity;
        }

        return $out;
    }

    /**
     * طلب جديد من الموقع. بيرجع [الطلب, اتعمل جديد؟]. نفس external_id مرتين = نفس الطلب.
     * @param array $data validated: external_id, customer{}, items[{barcode|sku|variant_id, quantity}], shipping_fee, discount, payment{}, note
     */
    /**
     * نفس رقم الطلب جه تاني: لو هو نفس الطلب (إعادة محاولة من الموقع) بنرجّعه زي ما هو.
     * لو طلب مختلف بنفس الرقم (مثلاً داتابيز الموقع اتعملت من جديد والترقيم رجع من الأول)
     * بنرفض بـ 409 عشان الموقع ياخد رقم جديد، بدل ما الطلب الجديد يضيع.
     */
    private function sameOrNothing(OnlineOrder $existing, array $data): OnlineOrder
    {
        $phone = fn ($p) => preg_replace('/\D+/', '', (string) $p);
        try {
            $want = array_map(fn ($l) => (int) $l['quantity'], $this->resolveLines($data['items']));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            $want = []; // صنف اتوقف من ساعتها: نكتفي بمقارنة التليفون
        }
        $have = $existing->items()->get(['variant_id', 'quantity'])
            ->groupBy('variant_id')->map(fn ($g) => (int) $g->sum('quantity'))->all();
        ksort($want);
        ksort($have);

        $same = $phone($existing->customer_phone) === $phone($data['customer']['phone'] ?? '')
            && ($want === [] || $want == $have);

        abort_unless($same, response()->json([
            'message' => 'رقم الطلب ده متسجل قبل كده لطلب تاني.',
            'code' => 'external_id_conflict',
        ], 409));

        return $existing;
    }

    public function createFromStorefront(array $data): array
    {
        $tid = $this->tenantId();

        if ($existing = OnlineOrder::where('external_id', $data['external_id'])->first()) {
            return [$this->sameOrNothing($existing, $data), false];
        }

        return DB::transaction(function () use ($data, $tid) {
            // طلب واحد في المرة لكل محل عشان طلبين على آخر قطعة مايعدّوش مع بعض
            DB::table('tenants')->where('id', $tid)->lockForUpdate()->first();

            if ($existing = OnlineOrder::where('external_id', $data['external_id'])->first()) {
                return [$this->sameOrNothing($existing, $data), false];
            }

            $lines = $this->resolveLines($data['items']);
            $avail = $this->available(array_keys($lines));

            $short = [];
            foreach ($lines as $vid => $l) {
                if ($l['quantity'] > ($avail[$vid] ?? 0)) {
                    $short[] = ['variant_id' => $vid, 'sku' => $l['variant']->sku, 'barcode' => $l['variant']->barcode,
                        'requested' => $l['quantity'], 'available' => (int) ($avail[$vid] ?? 0)];
                }
            }
            if ($short) {
                abort(response()->json(['message' => 'بعض الأصناف مش متاحة بالكمية المطلوبة.', 'code' => 'out_of_stock', 'items' => $short], 422));
            }

            $subtotal = 0;
            foreach ($lines as $l) {
                $subtotal += $l['price'] * $l['quantity'];
            }
            // ---- العروض والكوبون (بتتحسب هنا، مش في الموقع) ----
            $customerKey = self::phoneKey($data['customer']['phone'] ?? null);
            $promoLines = [];
            foreach ($lines as $vid => $l) {
                $promoLines[$vid] = ['variant_id' => $vid, 'product_id' => $l['variant']->product_id, 'category_id' => $l['variant']->product?->category_id,
                    'unit_price' => $l['price'], 'quantity' => $l['quantity']];
            }
            $promo = $this->promotions->evaluate($promoLines, ['channel' => 'online', 'code' => $data['coupon'] ?? null, 'customer_key' => $customerKey]);
            if (! empty($data['coupon']) && ! ($promo['coupon']['valid'] ?? false)) {
                abort(response()->json(['message' => $promo['coupon']['message'] ?? 'الكوبون غير صالح.', 'code' => 'coupon_invalid'], 422));
            }
            $net = [];
            foreach ($lines as $vid => $l) {
                $net[$vid] = $l['price'] * $l['quantity'] - $promo['lines'][$vid];
            }
            $shares = $this->promotions->allocate($net, $promo['order_discount']);
            foreach ($lines as $vid => &$l) {
                $l['discount'] = $promo['lines'][$vid] + $shares[$vid];
            }
            unset($l);

            $extra = Money::cents($data['discount'] ?? 0);
            $discount = $promo['discount'] + $extra;
            $shipping = $promo['free_shipping'] ? 0 : Money::cents($data['shipping_fee'] ?? 0);
            abort_if($discount > $subtotal, 422, 'الخصم أكبر من قيمة الطلب.');

            $c = $data['customer'];
            $p = $data['payment'] ?? [];
            $order = OnlineOrder::create([
                'number' => 'W-' . str_pad((string) Counter::next($tid, 'online_order'), 6, '0', STR_PAD_LEFT),
                'external_id' => $data['external_id'],
                'status' => 'new',
                'customer_name' => $c['name'],
                'customer_phone' => $c['phone'],
                'customer_email' => $c['email'] ?? null,
                'city' => $c['city'] ?? null,
                'address' => $c['address'],
                'customer_note' => $data['note'] ?? null,
                'subtotal' => Money::fmt($subtotal),
                'discount' => Money::fmt($discount),
                'coupon' => ($promo['coupon']['applied'] ?? false) ? $promo['coupon']['code'] : null,
                'shipping_fee' => Money::fmt($shipping),
                'total' => Money::fmt($subtotal - $discount + $shipping),
                'payment_method' => $p['method'] ?? 'cod',
                'payment_status' => ($p['status'] ?? 'pending') === 'paid' ? 'paid' : 'pending',
                'payment_reference' => $p['reference'] ?? null,
                'source' => trim((string) ($data['source'] ?? '')) !== '' ? mb_substr(trim($data['source']), 0, 100) : null,
            ]);

            foreach ($lines as $vid => $l) {
                $order->items()->create([
                    'variant_id' => $vid,
                    'quantity' => $l['quantity'],
                    'unit_price' => Money::fmt($l['price']),
                    'unit_cost' => $l['variant']->effectiveCostPrice($l['variant']->product),
                    'discount' => Money::fmt($l['discount']),
                    'line_total' => Money::fmt($l['price'] * $l['quantity'] - $l['discount']),
                ]);
            }
            $this->promotions->redeem($promo['applied'], ['online_order_id' => $order->id], $customerKey);
            $this->event($order, 'created', $promo['applied'] ? 'عروض: ' . implode('، ', array_map(fn ($a) => $a['name'], $promo['applied'])) : null, null);

            return [$order, true];
        });
    }

    /** @return array<int, array{variant: ProductVariant, quantity:int, price:int}> مجمّعة بالصنف */
    private function resolveLines(array $items): array
    {
        $lines = [];
        foreach ($items as $i => $it) {
            $q = ProductVariant::with('product')->where('is_active', true)
                ->whereHas('product', fn ($p) => $p->where('is_active', true));
            if (! empty($it['variant_id'])) {
                $q->whereKey($it['variant_id']);
            } elseif (! empty($it['barcode'])) {
                $q->where('barcode', $it['barcode']);
            } else {
                $q->where('sku', $it['sku'] ?? '');
            }
            $v = $q->first();
            abort_unless($v, 422, 'صنف غير موجود أو موقوف: ' . ($it['barcode'] ?? $it['sku'] ?? $it['variant_id'] ?? ('#' . ($i + 1))));

            $lines[$v->id] ??= ['variant' => $v, 'quantity' => 0, 'price' => Money::cents($v->effectiveSalePrice($v->product))];
            $lines[$v->id]['quantity'] += (int) $it['quantity'];
        }

        ksort($lines);

        return $lines;
    }

    // ===================== دورة حياة الطلب =====================

    private function locked(int $id): OnlineOrder
    {
        return OnlineOrder::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function setBranch(User $user, int $id, ?int $branchId): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($user, $branchId) {
            abort_unless(in_array($o->status, OnlineOrder::RESERVING, true), 422, 'مينفعش تغيّر الفرع بعد الشحن.');
            if ($branchId) {
                $loc = StockLocation::make(StockLocation::BRANCH, $branchId);
                $loc->activeModel();
                $loc->assertAccess($user);
            }
            $o->update(['branch_id' => $branchId]);

            return ['branch', $branchId ? Branch::find($branchId)?->name : 'بدون فرع'];
        }, $user, notify: false);
    }

    public function confirm(User $user, int $id): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) {
            abort_unless($o->status === 'new', 422, 'الطلب مش جديد.');
            $o->update(['status' => 'confirmed', 'confirmed_at' => now()]);

            return ['confirmed', null];
        }, $user);
    }

    /** الشحن: بيخصم الكميات من مخزون الفرع المحدد */
    public function ship(User $user, int $id, ?int $branchId = null): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($user, $branchId) {
            abort_unless(in_array($o->status, OnlineOrder::RESERVING, true), 422, 'الطلب لازم يكون جديد أو مؤكد عشان يتشحن.');
            $branchId ??= $o->branch_id;
            abort_unless($branchId, 422, 'اختار الفرع اللي هيجهّز الطلب الأول.');

            $loc = StockLocation::make(StockLocation::BRANCH, $branchId);
            $loc->activeModel();
            $loc->assertAccess($user);

            $allowNegative = (bool) (app(CurrentTenant::class)->get()?->settings['allow_negative_stock'] ?? false);
            foreach ($o->items()->orderBy('variant_id')->get() as $item) {
                $this->stock->change($loc, $item->variant_id, -$item->quantity, 'online_order', $user->id, null, 'online_order', $o->id, $allowNegative);
            }

            $o->update(['status' => 'shipped', 'branch_id' => $branchId, 'stock_deducted' => true, 'shipped_at' => now()]);

            return ['shipped', Branch::find($branchId)?->name];
        }, $user);
    }

    public function deliver(User $user, int $id, bool $paid): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($paid) {
            abort_unless($o->status === 'shipped', 422, 'الطلب لازم يكون اتشحن الأول.');
            $o->update(array_filter([
                'status' => 'delivered', 'delivered_at' => now(),
                'payment_status' => $paid ? 'paid' : null,
            ]));

            return ['delivered', $paid ? 'اتحصّل' : null];
        }, $user);
    }

    public function cancel(?User $user, int $id, ?string $reason, bool $byStore = false): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($reason, $byStore) {
            abort_unless(in_array($o->status, OnlineOrder::RESERVING, true), 422,
                $byStore ? 'الطلب اتشحن خلاص ومينفعش يتلغي من الموقع.' : 'الطلب اتشحن، استخدم «مرتجع» بدل الإلغاء.');
            $o->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $this->promotions->release(['online_order_id' => $o->id]); // الكوبون يرجع متاح

            return ['cancelled', $byStore ? 'من الموقع' . ($reason ? ": $reason" : '') : $reason];
        }, $user, notify: ! $byStore);
    }

    /** مرتجع بعد الشحن/التسليم: الكميات بترجع لنفس الفرع */
    public function returnOrder(User $user, int $id, ?string $reason): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($user, $reason) {
            abort_unless(in_array($o->status, ['shipped', 'delivered'], true), 422, 'المرتجع بيكون بعد الشحن بس.');
            if ($o->stock_deducted) {
                $loc = StockLocation::make(StockLocation::BRANCH, $o->branch_id);
                foreach ($o->items()->orderBy('variant_id')->get() as $item) {
                    $this->stock->change($loc, $item->variant_id, $item->quantity, 'online_return', $user->id, $reason, 'online_order', $o->id, true);
                }
            }
            $o->update(['status' => 'returned', 'returned_at' => now(), 'stock_deducted' => false, 'cancel_reason' => $reason]);

            return ['returned', $reason];
        }, $user);
    }

    public function setPayment(User $user, int $id, string $status, ?string $reference): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($status, $reference) {
            $o->update(array_filter(['payment_status' => $status, 'payment_reference' => $reference]));

            return ['payment', $status];
        }, $user);
    }

    /**
     * الموقع بيبلغ بنتيجة الدفع الأونلاين. مدفوع = يتسجل (مرة واحدة)، فشل = يتسجل في سجل الطلب بس
     * (الموقع هو اللي بيلغي الطلب لو العميل ماكملش).
     */
    public function paymentFromStore(int $id, string $status, ?string $reference): OnlineOrder
    {
        return $this->transition($id, function (OnlineOrder $o) use ($status, $reference) {
            if ($status === 'paid' && $o->payment_status !== 'paid') {
                $o->update(array_filter(['payment_status' => 'paid', 'payment_reference' => $reference]));

                return ['payment', 'paid · من الموقع' . ($reference ? " ($reference)" : '')];
            }

            return ['payment', $status === 'paid' ? 'paid (مكرر)' : 'الدفع الأونلاين فشل' . ($reference ? " ($reference)" : '')];
        }, null, notify: false);
    }

    private function transition(int $id, callable $fn, ?User $user, bool $notify = true): OnlineOrder
    {
        [$order, $old, $event] = DB::transaction(function () use ($id, $fn, $user) {
            $o = $this->locked($id);
            $old = ['status' => $o->status, 'payment_status' => $o->payment_status, 'branch_id' => $o->branch_id];
            [$event, $note] = $fn($o);
            $this->event($o, $event, $note, $user?->id);
            if ($old['status'] !== $o->status) {
                Audit::log('online_order_status', $o, ['status' => $old['status']], ['status' => $o->status], $note);
            }

            return [$o->fresh(), $old, $event];
        });

        if ($notify && $event !== 'branch') {
            $this->notifyWebsite($order);
        }

        return $order;
    }

    private function event(OnlineOrder $o, string $event, ?string $note, ?int $userId): void
    {
        $o->events()->create(['event' => $event, 'note' => $note ? mb_substr($note, 0, 255) : null, 'user_id' => $userId, 'created_at' => now()]);
    }

    // ===================== إبلاغ الموقع =====================

    public function payload(OnlineOrder $o): array
    {
        return [
            'external_id' => $o->external_id,
            'number' => $o->number,
            'status' => $o->status,
            'payment_status' => $o->payment_status,
            'total' => $o->total,
            'cancel_reason' => $o->cancel_reason,
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }

    /** بيبعت حالة الطلب لموقع المحل (لو مسجّل webhook) بتوقيع HMAC. الفشل مابيوقفش العملية. */
    public function notifyWebsite(OnlineOrder $o): void
    {
        $s = OnlineSetting::current();
        if (! $s->webhook_url) {
            return;
        }
        $target = self::publicTarget($s->webhook_url);
        if ($target === null) {
            OnlineOrder::whereKey($o->id)->update(['webhook_status' => 'failed: عنوان غير مسموح']);

            return;
        }

        $body = json_encode(['event' => 'order.updated', 'order' => $this->payload($o), 'sent_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE);
        $sig = 'sha256=' . hash_hmac('sha256', $body, (string) $s->webhook_secret);

        try {
            $res = self::pinnedHttp($target)->withHeaders(['X-POS-Signature' => $sig, 'X-POS-Event' => 'order.updated'])
                ->withBody($body, 'application/json')->post($s->webhook_url);
            $status = $res->successful() ? 'ok' : 'failed: HTTP ' . $res->status();
        } catch (\Throwable $e) {
            $status = 'failed: ' . mb_substr($e->getMessage(), 0, 80);
        }

        OnlineOrder::whereKey($o->id)->update(['webhook_status' => $status]);
    }

    /**
     * عنوان الـ webhook لازم يكون https ومش بيشاور على السيرفر نفسه أو شبكة داخلية
     * (عشان محدش يستخدمه يوصل لخدمات المنصة الداخلية).
     */
    /** @var callable|null للاختبارات: بديل لـ gethostbynamel */
    public static $resolver = null;

    public static function isPublicHttpsUrl(string $url): bool
    {
        return self::publicTarget($url) !== null;
    }

    /**
     * العنوان اللي اتفحص (host + port + IP). الإرسال بيروح على نفس الـ IP ده بالظبط
     * (CURLOPT_RESOLVE)، عشان الدومين مايتحلّش تاني لعنوان داخلي بين الفحص والإرسال (DNS rebinding).
     *
     * @return array{host: string, port: int, ip: string}|null
     */
    public static function publicTarget(string $url): ?array
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        $host = trim($parts['host'], '[]');
        if (in_array(strtolower($host), ['localhost'], true) || str_ends_with(strtolower($host), '.local') || str_ends_with(strtolower($host), '.internal')) {
            return null;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ((self::$resolver ?? 'gethostbynamel')($host) ?: []);
        if (! $ips) {
            return null;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return ['host' => $host, 'port' => (int) ($parts['port'] ?? 443), 'ip' => $ips[0]];
    }

    /** Http client مقفول على الـ IP اللي اتفحص */
    public static function pinnedHttp(array $target): \Illuminate\Http\Client\PendingRequest
    {
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];

        return Http::timeout(5)->withoutRedirecting()->withOptions([
            'curl' => [CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $ip]],
        ]);
    }
}

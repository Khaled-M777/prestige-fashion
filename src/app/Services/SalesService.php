<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleExchange;
use App\Models\SaleReturn;
use App\Models\Shift;
use App\Models\User;
use App\Support\Audit;
use App\Support\Counter;
use App\Support\CurrentTenant;
use App\Support\Money;
use App\Support\Tax;
use App\Support\TenantSettings;
use App\Support\StockLocation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class SalesService
{
    public function __construct(private StockService $stock, private LedgerService $ledger, private PromotionService $promotions)
    {
    }

    /**
     * الوردية المفتوحة اللي المستخدم شغال عليها: وردية واحدة لكل فرع، وكل اللي في الفرع بيشتغلوا عليها.
     * الفرع: اللي البرنامج باعته في X-Branch-Id (المالك يقدر يتنقل بين الفروع)، أو فرع المستخدم لو ليه فرع واحد.
     */
    public function openShiftFor(User $user, ?int $branchId = null): ?Shift
    {
        $branchId ??= $this->activeBranchId($user);
        if ($branchId) {
            return Shift::where('branch_id', $branchId)->where('status', 'open')->orderBy('id')->first();
        }

        // من غير فرع محدد (مستخدم ليه أكتر من فرع ومابعتش فرع): أول وردية مفتوحة في فروعه
        $q = Shift::where('status', 'open')->orderBy('id');
        if (! $user->is_owner) {
            $q->whereIn('branch_id', $user->branches()->pluck('branches.id'));
        }

        return $q->first();
    }

    /** الفرع الحالي: من X-Branch-Id (لو مسموح للمستخدم)، أو الفرع الوحيد بتاعه */
    public function activeBranchId(User $user): ?int
    {
        $h = (int) request()->header('X-Branch-Id');
        if ($h > 0 && $user->canAccessBranch($h) && \App\Models\Branch::whereKey($h)->exists()) {
            return $h;
        }
        if (! $user->is_owner) {
            $ids = $user->branches()->pluck('branches.id');
            if ($ids->count() === 1) {
                return (int) $ids->first();
            }
        }

        return null;
    }

    /**
     * @param array $data items[{variant_id,quantity,unit_price?,discount?}], payments[{method,amount}], note?, client_uuid?
     * @return array{0:Sale,1:bool} [الفاتورة, اتعملت جديدة؟]
     */
    public function create(User $user, array $data): array
    {
        $tenant = app(CurrentTenant::class)->get();

        if (! empty($data['client_uuid'])) {
            $existing = Sale::where('client_uuid', $data['client_uuid'])->first();
            if ($existing) {
                return [$existing, false];
            }
        }

        $shift = $this->openShiftFor($user);
        abort_unless($shift, 422, 'لازم تفتح وردية الأول قبل البيع.');

        $location = StockLocation::make(StockLocation::BRANCH, $shift->branch_id);
        $location->activeModel();
        $location->assertAccess($user);

        $customer = null;
        if (! empty($data['customer_id'])) {
            $customer = Customer::find($data['customer_id']);
            abort_unless($customer && $customer->is_active, 422, 'العميل غير موجود أو غير نشط.');
            abort_if(\App\Support\CustomerBranch::enabled() && $customer->branch_scope && (int) $customer->branch_scope !== $shift->branch_id, 422, 'العميل ده تبع فرع تاني.');
        }

        $variants = ProductVariant::with('product')
            ->whereIn('id', array_column($data['items'], 'variant_id'))->get()->keyBy('id');

        $lines = [];
        $subtotal = 0;
        $discountTotal = 0;
        $overrides = 0;

        foreach ($data['items'] as $item) {
            $variant = $variants->get($item['variant_id']);
            abort_unless($variant && $variant->is_active, 422, 'صنف غير موجود أو غير نشط.');
            abort_unless(\App\Support\BranchContext::get()->allows((int) $variant->product?->branch_scope, $shift->branch_id), 422, 'الصنف ' . $variant->product?->name . ' تبع فرع تاني.');

            $systemPrice = Money::cents($variant->effectiveSalePrice($variant->product));
            $price = array_key_exists('unit_price', $item) && $item['unit_price'] !== null
                ? Money::cents($item['unit_price']) : $systemPrice;

            if ($price !== $systemPrice) {
                $overrides++;
                abort_unless($user->can('sales.price_override'), 403, 'ليس لديك صلاحية تغيير السعر.');
            }

            $gross = $price * $item['quantity'];
            $discount = Money::cents($item['discount'] ?? 0);

            if ($discount > 0) {
                abort_unless($user->can('sales.discount'), 403, 'ليس لديك صلاحية الخصم.');
            }
            abort_if($discount < 0 || $discount > $gross, 422, 'قيمة الخصم غير صحيحة.');

            $subtotal += $gross;

            $lines[] = [
                'variant_id' => $variant->id,
                'product_id' => $variant->product_id,
                'category_id' => $variant->product?->category_id,
                'manual_discount' => $discount,
                'quantity' => $item['quantity'],
                'unit_price' => $price,
                'unit_cost' => $variant->effectiveCostPrice($variant->product),
                'discount' => $discount,
                'line_total' => $gross - $discount,
            ];
        }

        // ---- العروض (بتتحسب هنا على السيرفر: الكاشير مايقدرش يغيّرها) ----
        // فاتورة أوفلاين: اتطبعت واتدفعت من غير عروض، فبتتسجّل زي ما هي بالظبط
        $customerKey = $customer ? 'customer:' . $customer->id : null;
        $promo = \App\Support\Offline::active() ? ['lines' => array_fill(0, count($lines), 0), 'order_discount' => 0, 'applied' => [], 'coupon' => null, 'discount' => 0] : $this->promotions->evaluate(array_map(fn ($l) => [
            'variant_id' => $l['variant_id'], 'product_id' => $l['product_id'], 'category_id' => $l['category_id'],
            'unit_price' => $l['unit_price'], 'quantity' => $l['quantity'],
        ], $lines), ['channel' => 'pos', 'branch_id' => $shift->branch_id, 'code' => $data['coupon'] ?? null, 'customer_key' => $customerKey]);
        if (! empty($data['coupon']) && ! \App\Support\Offline::active() && ! ($promo['coupon']['valid'] ?? false)) {
            abort(422, $promo['coupon']['message'] ?? 'الكوبون غير صالح.');
        }
        $shares = $this->promotions->allocate(
            array_map(fn ($l, $k) => $l['unit_price'] * $l['quantity'] - $promo['lines'][$k], $lines, array_keys($lines)),
            $promo['order_discount']
        );
        $discountTotal = 0;
        foreach ($lines as $k => &$l) {
            $gross = $l['unit_price'] * $l['quantity'];
            $l['promo_discount'] = $promo['lines'][$k] + $shares[$k];
            $l['discount'] = min($gross, $l['promo_discount'] + $l['manual_discount']);
            $l['line_total'] = $gross - $l['discount'];
            $discountTotal += $l['discount'];
        }
        unset($l);

        $total = $subtotal - $discountTotal;

        // ضريبة القيمة المضافة (لو العميل فعّلها): الأسعار شاملة الضريبة فالإجمالي مابيتغيّرش
        $taxCfg = TenantSettings::for($tenant)['tax'] ?? [];
        $taxRate = ! empty($taxCfg['enabled']) ? (float) ($taxCfg['rate'] ?? 0) : null;
        $taxTotal = Tax::extract($total, $taxRate);

        $paid = 0;
        $cash = 0;
        $credit = 0;
        foreach ($data['payments'] as $p) {
            $amount = Money::cents($p['amount']);
            $paid += $amount;
            if ($p['method'] === 'cash') {
                $cash += $amount;
            }
            if ($p['method'] === 'credit') {
                $credit += $amount;
            }
        }

        if ($credit > 0) {
            abort_unless($customer, 422, 'اختر العميل للبيع الآجل.');
            abort_unless($user->can('customers.credit'), 403, 'ليس لديك صلاحية البيع الآجل.');
        }

        abort_if($paid < $total, 422, 'المبلغ المدفوع أقل من إجمالي الفاتورة.');
        $change = $paid - $total;
        abort_if($change > $cash, 422, 'الباقي لا يمكن أن يزيد عن المدفوع كاش.');

        $allowNegative = (bool) ($tenant?->settings['allow_negative_stock'] ?? false) || \App\Support\Offline::allowNegative();

        try {
            $sale = $this->persist($user, $shift, $data, $lines, $subtotal, $discountTotal, $total, $paid, $change, $location, $allowNegative, $tenant, $customer, $credit, $overrides, $taxRate, $taxTotal, $promo, $customerKey);
        } catch (UniqueConstraintViolationException $e) {
            // نفس الفاتورة اتبعتت مرتين في نفس اللحظة (إعادة محاولة / مزامنة أوفلاين): نرجّع اللي اتحفظت
            $existing = ! empty($data['client_uuid']) ? Sale::where('client_uuid', $data['client_uuid'])->first() : null;
            if (! $existing) {
                throw $e;
            }

            return [$existing, false];
        }

        return [$sale, true];
    }

    private function persist(User $user, Shift $shift, array $data, array $lines, int $subtotal, int $discountTotal, int $total, int $paid, int $change, StockLocation $location, bool $allowNegative, $tenant, ?Customer $customer, int $credit, int $overrides, ?float $taxRate, int $taxTotal, array $promo, ?string $customerKey): Sale
    {
        return DB::transaction(function () use ($user, $shift, $data, $lines, $subtotal, $discountTotal, $total, $paid, $change, $location, $allowNegative, $tenant, $customer, $credit, $overrides, $taxRate, $taxTotal, $promo, $customerKey) {
            // قفل على الوردية: لو حد بيقفلها في نفس اللحظة، يا البيع يدخل قبل القفل يا يترفض (النقدية المتوقعة تفضل مظبوطة)
            $this->lockOpenShift($shift->id);

            $sale = Sale::create([
                'number' => 'S-' . str_pad((string) Counter::next($tenant->id, 'sale'), 6, '0', STR_PAD_LEFT),
                'client_uuid' => $data['client_uuid'] ?? null,
                'branch_id' => $shift->branch_id,
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'customer_id' => $customer?->id,
                'status' => 'completed',
                'subtotal' => Money::fmt($subtotal),
                'discount_total' => Money::fmt($discountTotal),
                'total' => Money::fmt($total),
                'tax_rate' => $taxRate,
                'tax_total' => Money::fmt($taxTotal),
                'paid_total' => Money::fmt($paid),
                'change_due' => Money::fmt($change),
                'note' => $data['note'] ?? null,
                'coupon' => $promo['coupon']['applied'] ?? false ? $promo['coupon']['code'] : null,
                'offline_ref' => \App\Support\Offline::ref(),
            ]);
            if ($at = \App\Support\Offline::at()) {
                $sale->forceFill(['created_at' => $at])->saveQuietly();
            }

            $this->promotions->redeem($promo['applied'], ['sale_id' => $sale->id], $customerKey);

            usort($lines, fn ($a, $b) => $a['variant_id'] <=> $b['variant_id']);

            foreach ($lines as $l) {
                $sale->items()->create([
                    'variant_id' => $l['variant_id'],
                    'quantity' => $l['quantity'],
                    'unit_price' => Money::fmt($l['unit_price']),
                    'unit_cost' => $l['unit_cost'],
                    'discount' => Money::fmt($l['discount']),
                    'line_total' => Money::fmt($l['line_total']),
                ]);

                $this->stock->change($location, $l['variant_id'], -$l['quantity'], 'sale',
                    $user->id, null, 'sale', $sale->id, $allowNegative);
            }

            foreach ($data['payments'] as $p) {
                $sale->payments()->create(['method' => $p['method'], 'amount' => Money::fmt(Money::cents($p['amount']))]);
            }

            if ($credit > 0) {
                $this->ledger->customer($customer->id, $credit, 'sale_credit', $user->id, null, 'sale', $sale->id, null, $shift->id, true);
            }

            if (\App\Support\Offline::active()) {
                $this->flagNegative($location, array_column($lines, 'variant_id'), 'sale', $sale->number);
            }

            $manual = array_sum(array_column($lines, 'manual_discount'));
            if ($manual > 0 || $overrides > 0) {
                Audit::log('sale_discount', $sale, [], [
                    'discount_total' => Money::fmt($discountTotal), 'manual_discount' => Money::fmt($manual), 'price_overrides' => $overrides, 'total' => Money::fmt($total),
                    'promotions' => array_map(fn ($a) => $a['name'] . ': ' . Money::fmt($a['amount']), $promo['applied']),
                ]);
            }

            return $sale;
        });
    }

    /** عملية أوفلاين خلّت رصيد صنف بالسالب: بتتسجّل في سجل العمليات عشان حد يراجع الجرد */
    private function flagNegative(StockLocation $location, array $variantIds, string $what, string $ref): void
    {
        $neg = DB::table('stock_levels')->where('location_type', $location->type)->where('location_id', $location->id)
            ->whereIn('variant_id', $variantIds)->where('quantity', '<', 0)->pluck('quantity', 'variant_id');
        if ($neg->isNotEmpty()) {
            Audit::log('offline_negative_stock', null, [], ['ref' => $ref, 'type' => $what, 'location' => $location->type . ':' . $location->id, 'variants' => $neg->all()]);
        }
    }

    private function lockOpenShift(int $shiftId): void
    {
        $locked = Shift::whereKey($shiftId)->lockForUpdate()->first();
        abort_unless($locked && $locked->status === 'open', 422, 'الوردية اتقفلت، افتح وردية جديدة.');
    }

    public function void(User $user, int $saleId, ?string $reason): Sale
    {
        return DB::transaction(function () use ($user, $saleId, $reason) {
            $sale = Sale::whereKey($saleId)->lockForUpdate()->firstOrFail();
            $location = StockLocation::make(StockLocation::BRANCH, $sale->branch_id);
            $location->assertAccess($user);

            abort_unless($sale->status === 'completed', 422, 'الفاتورة ملغاة بالفعل.');
            abort_if($sale->returns()->exists(), 422, 'لا يمكن إلغاء فاتورة عليها مرتجعات.');
            abort_if($sale->exchanges()->exists(), 422, 'لا يمكن إلغاء فاتورة عليها استبدال، استخدم المرتجع.');
            abort_unless(Shift::whereKey($sale->shift_id)->where('status', 'open')->exists(), 422, 'لا يمكن إلغاء فاتورة من وردية مغلقة، استخدم المرتجع.');

            foreach ($sale->items()->orderBy('variant_id')->get() as $item) {
                $this->stock->change($location, $item->variant_id, $item->quantity, 'sale_void',
                    $user->id, null, 'sale', $sale->id, true);
            }

            $credit = Money::cents($sale->payments()->where('method', 'credit')->sum('amount'));
            if ($credit > 0 && $sale->customer_id) {
                $this->ledger->customer($sale->customer_id, -$credit, 'sale_void', $user->id, $reason, 'sale', $sale->id);
            }

            Audit::log('sale_voided', $sale, [], ['total' => $sale->total], $reason);
            $this->promotions->release(['sale_id' => $sale->id]); // العروض والكوبونات ترجع متاحة

            $sale->update([
                'status' => 'voided', 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason,
            ]);

            return $sale;
        });
    }

    /** @param array<int,array{sale_item_id:int,quantity:int}> $items */
    public function refund(User $user, int $saleId, array $items, string $method, ?string $reason): SaleReturn
    {
        return DB::transaction(function () use ($user, $saleId, $items, $method, $reason) {
            $sale = Sale::whereKey($saleId)->lockForUpdate()->firstOrFail();
            $location = StockLocation::make(StockLocation::BRANCH, $sale->branch_id);
            $location->assertAccess($user);

            abort_unless($sale->status === 'completed', 422, 'لا يمكن عمل مرتجع على فاتورة ملغاة.');
            abort_if($method === 'credit' && ! $sale->customer_id, 422, 'الفاتورة غير مربوطة بعميل، لا يمكن الرد على حسابه.');

            $shift = $this->openShiftFor($user);
            abort_unless($shift && $shift->branch_id === $sale->branch_id, 422, 'لازم يكون عندك وردية مفتوحة في نفس فرع الفاتورة.');
            $this->lockOpenShift($shift->id);

            $saleItems = SaleItem::where('sale_id', $sale->id)->lockForUpdate()->get()->keyBy('id');

            $total = 0;
            $rows = [];
            foreach ($items as $it) {
                $line = $saleItems->get($it['sale_item_id']);
                abort_unless($line, 422, 'صنف غير موجود في هذه الفاتورة.');
                abort_if($it['quantity'] > $line->quantity - $line->returned_quantity, 422, 'كمية المرتجع أكبر من المتاح للإرجاع.');

                // قيمة القطعة بعد الخصم (التقريب على آخر قطعة بيضمن إن مجموع المرتجعات = قيمة السطر بالظبط)
                $lineCents = Money::cents($line->line_total);
                $alreadyReturned = $line->returned_quantity;
                $remainingAfter = $line->quantity - $alreadyReturned - $it['quantity'];
                if ($remainingAfter === 0) {
                    $refunded = DB::table('sale_return_items')->where('sale_item_id', $line->id)->sum('amount');
                    $amount = $lineCents - Money::cents($refunded);
                } else {
                    $amount = (int) round($lineCents * $it['quantity'] / $line->quantity);
                }

                $total += $amount;
                $rows[] = [$line, $it['quantity'], $amount, ! empty($it['defective'])];
            }

            $return = SaleReturn::create([
                'number' => 'R-' . str_pad((string) Counter::next(app(CurrentTenant::class)->id(), 'return'), 6, '0', STR_PAD_LEFT),
                'sale_id' => $sale->id,
                'branch_id' => $sale->branch_id,
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'refund_method' => $method,
                'refund_total' => Money::fmt($total),
                'reason' => $reason,
            ]);
            if ($at = \App\Support\Offline::at()) {
                $return->forceFill(['created_at' => $at])->saveQuietly();
            }

            usort($rows, fn ($a, $b) => $a[0]->variant_id <=> $b[0]->variant_id);

            $defectiveRows = [];
            foreach ($rows as [$line, $qty, $amount, $defective]) {
                if ($defective) {
                    $defectiveRows[] = [$line->variant_id, $qty];
                }
                $return->items()->create([
                    'sale_item_id' => $line->id, 'variant_id' => $line->variant_id,
                    'quantity' => $qty, 'amount' => Money::fmt($amount),
                ]);
                $line->update(['returned_quantity' => $line->returned_quantity + $qty]);
                $this->stock->change($location, $line->variant_id, $qty, 'sale_return',
                    $user->id, null, 'sale_return', $return->id, true);
            }

            // القطع البايظة: بترجع للمخزون في السجل وبعدين على طول بتطلع للديفوهات (مابتتعرضش للبيع تاني)
            foreach ($defectiveRows as [$variantId, $qty]) {
                app(DefectService::class)->register($user, $location, $variantId, $qty, 'مرتجع من الفاتورة ' . $sale->number, 'return', $return->id, true);
            }

            Audit::log('sale_refunded', $return, [], ['sale_id' => $sale->id, 'amount' => Money::fmt($total), 'method' => $method], $reason);

            if ($method === 'credit') {
                $this->ledger->customer($sale->customer_id, -$total, 'refund_credit', $user->id, $reason,
                    'sale_return', $return->id, null, $shift->id);
            }

            return $return;
        });
    }

    /**
     * استبدال على نفس الفاتورة (من غير فاتورة جديدة):
     *  - القطع اللي رجعت بتتشال من سطور الفاتورة الأصلية وبترجع المخزون (أو الديفوهات لو بايظة).
     *  - القطع الجديدة بتتضاف سطور على نفس الفاتورة وبتطلع من المخزون.
     *  - الفرق (جديد − مرتجع) بيتسجّل على الوردية المفتوحة دلوقتي: موجب العميل بيدفعه، سالب بيرجعله، صفر مفيش فلوس.
     * @param array $data items[{sale_item_id,quantity,defective?}], new_items[{variant_id,quantity,unit_price?,discount?}], method?, reason?, client_uuid?
     * @return array{0:Sale,1:SaleExchange,2:bool}
     */
    public function exchange(User $user, int $saleId, array $data): array
    {
        if (! empty($data['client_uuid'])) {
            $existing = SaleExchange::where('client_uuid', $data['client_uuid'])->first();
            if ($existing) {
                return [Sale::findOrFail($existing->sale_id), $existing, false];
            }
        }

        $tenant = app(CurrentTenant::class)->get();
        $allowNegative = (bool) ($tenant?->settings['allow_negative_stock'] ?? false) || \App\Support\Offline::allowNegative();

        return DB::transaction(function () use ($user, $saleId, $data, $tenant, $allowNegative) {
            $sale = Sale::whereKey($saleId)->lockForUpdate()->firstOrFail();
            $location = StockLocation::make(StockLocation::BRANCH, $sale->branch_id);
            $location->assertAccess($user);
            abort_unless($sale->status === 'completed', 422, 'لا يمكن الاستبدال على فاتورة ملغاة.');

            $shift = $this->openShiftFor($user, $sale->branch_id);
            abort_unless($shift, 422, 'لازم تكون وردية الفرع مفتوحة عشان تعمل استبدال.');
            $this->lockOpenShift($shift->id);

            // ---- القطع اللي راجعة (بنفس منطق المرتجع: قيمة القطعة بعد الخصم) ----
            $saleItems = SaleItem::where('sale_id', $sale->id)->lockForUpdate()->get()->keyBy('id');
            $in = [];
            $returned = 0;
            foreach ($data['items'] as $it) {
                $line = $saleItems->get($it['sale_item_id']);
                abort_unless($line, 422, 'صنف غير موجود في هذه الفاتورة.');
                $available = $line->quantity - $line->returned_quantity;
                abort_if($it['quantity'] > $available, 422, 'الكمية المستبدلة أكبر من المتاح في الفاتورة.');

                $lineCents = Money::cents($line->line_total);
                if ($it['quantity'] === $available) {
                    $refunded = Money::cents(DB::table('sale_return_items')->where('sale_item_id', $line->id)->sum('amount'));
                    $amount = $lineCents - $refunded;
                } else {
                    $amount = (int) round(($lineCents - Money::cents(DB::table('sale_return_items')->where('sale_item_id', $line->id)->sum('amount'))) * $it['quantity'] / $available);
                }
                $returned += $amount;
                $in[] = [$line, (int) $it['quantity'], $amount, ! empty($it['defective'])];
            }

            // ---- القطع الجديدة (سعر السيستم، والخصم/تغيير السعر بالصلاحيات) ----
            $variants = ProductVariant::with('product')->whereIn('id', array_column($data['new_items'], 'variant_id'))->get()->keyBy('id');
            $out = [];
            $newTotal = 0;
            foreach ($data['new_items'] as $item) {
                $variant = $variants->get($item['variant_id']);
                abort_unless($variant && $variant->is_active, 422, 'صنف غير موجود أو غير نشط.');
                abort_unless(\App\Support\BranchContext::get()->allows((int) $variant->product?->branch_scope, $sale->branch_id), 422, 'الصنف ' . $variant->product?->name . ' تبع فرع تاني.');
                $system = Money::cents($variant->effectiveSalePrice($variant->product));
                $price = isset($item['unit_price']) && $item['unit_price'] !== null ? Money::cents($item['unit_price']) : $system;
                if ($price !== $system) {
                    abort_unless($user->can('sales.price_override'), 403, 'ليس لديك صلاحية تغيير السعر.');
                }
                $gross = $price * $item['quantity'];
                $discount = Money::cents($item['discount'] ?? 0);
                if ($discount > 0) {
                    abort_unless($user->can('sales.discount'), 403, 'ليس لديك صلاحية الخصم.');
                }
                abort_if($discount < 0 || $discount > $gross, 422, 'قيمة الخصم غير صحيحة.');
                $newTotal += $gross - $discount;
                $out[] = ['variant' => $variant, 'quantity' => (int) $item['quantity'], 'price' => $price, 'discount' => $discount, 'total' => $gross - $discount];
            }

            $difference = $newTotal - $returned;
            $method = $difference === 0 ? null : ($data['method'] ?? 'cash');
            if ($method === 'credit') {
                abort_unless($sale->customer_id, 422, 'الفاتورة مش مربوطة بعميل، مينفعش الفرق يتسجّل على حسابه.');
                abort_unless($user->can('customers.credit'), 403, 'ليس لديك صلاحية البيع الآجل.');
            }

            $exchange = SaleExchange::create([
                'number' => 'X-' . str_pad((string) Counter::next($tenant->id, 'exchange'), 6, '0', STR_PAD_LEFT),
                'client_uuid' => $data['client_uuid'] ?? null,
                'sale_id' => $sale->id,
                'branch_id' => $sale->branch_id,
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'returned_total' => Money::fmt($returned),
                'new_total' => Money::fmt($newTotal),
                'difference' => Money::fmt($difference),
                'method' => $method,
                'reason' => $data['reason'] ?? null,
            ]);
            if ($at = \App\Support\Offline::at()) {
                $exchange->forceFill(['created_at' => $at])->saveQuietly();
            }

            // تعديل سطور الفاتورة الأصلية: الكمية والإجمالي والخصم بيقلّوا بنسبة القطع اللي رجعت
            usort($in, fn ($a, $b) => $a[0]->variant_id <=> $b[0]->variant_id);
            foreach ($in as [$line, $qty, $amount, $defective]) {
                $exchange->items()->create([
                    'direction' => 'in', 'sale_item_id' => $line->id, 'variant_id' => $line->variant_id,
                    'quantity' => $qty, 'amount' => Money::fmt($amount), 'defective' => $defective,
                ]);

                $newQty = $line->quantity - $qty;
                $newLineTotal = Money::cents($line->line_total) - $amount;
                $newDiscount = max(0, Money::cents($line->unit_price) * $newQty - $newLineTotal);
                if ($newQty === 0 && $line->returned_quantity === 0) {
                    $line->delete(); // السطر اتبدّل بالكامل
                } else {
                    $line->update(['quantity' => $newQty, 'line_total' => Money::fmt($newLineTotal), 'discount' => Money::fmt($newDiscount)]);
                }

                $this->stock->change($location, $line->variant_id, $qty, 'exchange_in', $user->id, 'استبدال ' . $exchange->number, 'sale_exchange', $exchange->id, true);
                if ($defective) {
                    app(DefectService::class)->register($user, $location, $line->variant_id, $qty, 'استبدال ' . $exchange->number . ' على الفاتورة ' . $sale->number, 'exchange', null, true);
                }
            }

            usort($out, fn ($a, $b) => $a['variant']->id <=> $b['variant']->id);
            foreach ($out as $o) {
                $created = $sale->items()->create([
                    'variant_id' => $o['variant']->id,
                    'quantity' => $o['quantity'],
                    'unit_price' => Money::fmt($o['price']),
                    'unit_cost' => $o['variant']->effectiveCostPrice($o['variant']->product),
                    'discount' => Money::fmt($o['discount']),
                    'line_total' => Money::fmt($o['total']),
                ]);
                $exchange->items()->create([
                    'direction' => 'out', 'sale_item_id' => $created->id, 'variant_id' => $o['variant']->id,
                    'quantity' => $o['quantity'], 'amount' => Money::fmt($o['total']),
                ]);
                $this->stock->change($location, $o['variant']->id, -$o['quantity'], 'exchange_out', $user->id, 'استبدال ' . $exchange->number, 'sale_exchange', $exchange->id, $allowNegative);
            }

            // إجماليات الفاتورة بعد التعديل (الضريبة بنفس النسبة اللي اتسجلت عليها)
            $items = SaleItem::where('sale_id', $sale->id)->get();
            $subtotal = $items->sum(fn ($i) => Money::cents($i->unit_price) * $i->quantity);
            $total = $items->sum(fn ($i) => Money::cents($i->line_total));
            $sale->update([
                'subtotal' => Money::fmt($subtotal),
                'discount_total' => Money::fmt($subtotal - $total),
                'total' => Money::fmt($total),
                'tax_total' => Money::fmt(Tax::extract($total, $sale->tax_rate !== null ? (float) $sale->tax_rate : null)),
            ]);

            if ($method === 'credit') {
                $this->ledger->customer($sale->customer_id, $difference, 'exchange_credit', $user->id, $exchange->number, 'sale_exchange', $exchange->id, null, $shift->id, true);
            }

            Audit::log('sale_exchanged', $sale, [], [
                'exchange' => $exchange->number, 'returned' => Money::fmt($returned), 'new' => Money::fmt($newTotal),
                'difference' => Money::fmt($difference), 'method' => $method, 'shift_id' => $shift->id,
            ], $data['reason'] ?? null);

            return [$sale->fresh(), $exchange, true];
        });
    }

    /** النقدية المتوقعة في الدرج: افتتاحي + كاش المبيعات − الباقي − مرتجعات كاش */
    public function expectedCash(Shift $shift): int
    {
        $cashIn = (int) round(DB::table('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.shift_id', $shift->id)->where('sales.status', 'completed')
            ->where('sale_payments.method', 'cash')->sum('sale_payments.amount') * 100);

        $change = (int) round(DB::table('sales')
            ->where('shift_id', $shift->id)->where('status', 'completed')->sum('change_due') * 100);

        $refunds = (int) round(DB::table('sale_returns')
            ->where('shift_id', $shift->id)->where('refund_method', 'cash')->sum('refund_total') * 100);

        // تحصيل ديون العملاء كاش في الوردية بيدخل الدرج، والمصروفات المدفوعة من الدرج بتخرج منه
        $collected = -Money::cents(DB::table('customer_transactions')
            ->where('shift_id', $shift->id)->where('type', 'payment')->where('method', 'cash')->sum('amount'));

        $spent = Money::cents(DB::table('expenses')
            ->where('shift_id', $shift->id)->whereNull('deleted_at')->sum('amount'));

        // فروق الاستبدال الكاش اللي اتعملت في الوردية دي (موجب دخل الدرج، سالب خرج منه)
        $exchanges = Money::cents(DB::table('sale_exchanges')
            ->where('shift_id', $shift->id)->where('method', 'cash')->sum('difference'));

        return Money::cents($shift->opening_cash) + $cashIn - $change - $refunds + $collected - $spent + $exchanges;
    }
}

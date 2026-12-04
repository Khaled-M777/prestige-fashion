<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * المكان الوحيد اللي بيغيّر أرصدة العملاء والموردين. كل تغيير بيتم داخل transaction
 * مع قفل على صف العميل/المورد، وبيتسجل في دفتر حسابات مابيتعدلش.
 *
 * الإشارة: موجب = بيزود المديونية (العميل مدين لنا / إحنا مدينين للمورد).
 */
class LedgerService
{
    public function customer(
        int $customerId,
        int $deltaCents,
        string $type,
        ?int $userId = null,
        ?string $note = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $method = null,
        ?int $shiftId = null,
        bool $enforceLimit = false,
    ): CustomerTransaction {
        return DB::transaction(function () use ($customerId, $deltaCents, $type, $userId, $note, $referenceType, $referenceId, $method, $shiftId, $enforceLimit) {
            $customer = Customer::withTrashed()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $new = Money::cents($customer->balance) + $deltaCents;

            if ($enforceLimit && $deltaCents > 0) {
                abort_if($new > Money::cents($customer->credit_limit), 422,
                    'تجاوز حد الائتمان للعميل (الحد ' . Money::fmt(Money::cents($customer->credit_limit)) . ' والرصيد بعد العملية ' . Money::fmt($new) . ').');
            }

            $customer->forceFill(['balance' => Money::fmt($new)])->save();

            return CustomerTransaction::create([
                'customer_id' => $customer->id,
                'type' => $type,
                'amount' => Money::fmt($deltaCents),
                'balance_after' => Money::fmt($new),
                'method' => $method,
                'shift_id' => $shiftId,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'user_id' => $userId,
                'note' => $note,
            ]);
        });
    }

    public function supplier(
        int $supplierId,
        int $deltaCents,
        string $type,
        ?int $userId = null,
        ?string $note = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $method = null,
    ): SupplierTransaction {
        return DB::transaction(function () use ($supplierId, $deltaCents, $type, $userId, $note, $referenceType, $referenceId, $method) {
            $supplier = Supplier::withTrashed()->whereKey($supplierId)->lockForUpdate()->firstOrFail();
            $new = Money::cents($supplier->balance) + $deltaCents;

            $supplier->forceFill(['balance' => Money::fmt($new)])->save();

            return SupplierTransaction::create([
                'supplier_id' => $supplier->id,
                'type' => $type,
                'amount' => Money::fmt($deltaCents),
                'balance_after' => Money::fmt($new),
                'method' => $method,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'user_id' => $userId,
                'note' => $note,
            ]);
        });
    }
}

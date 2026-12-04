<?php

namespace App\Support;

/** بيتحول لرد 422 تلقائياً مع تفاصيل الكمية المتاحة والمطلوبة */
class InsufficientStockException extends \RuntimeException
{
    public function __construct(public readonly int $variantId, public readonly int $available, public readonly int $requested)
    {
        parent::__construct("الكمية غير كافية: المتاح {$available} والمطلوب {$requested}.");
    }

    public function render($request)
    {
        return response()->json([
            'message' => $this->getMessage(),
            'variant_id' => $this->variantId,
            'available' => $this->available,
            'requested' => $this->requested,
        ], 422);
    }
}

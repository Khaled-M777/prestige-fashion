<?php

namespace App\Models\Concerns;

use App\Models\Scopes\BranchIsolationScope;
use App\Support\BranchContext;

/** سجلات بتتفصل لكل فرع لما "فصل الفروع" يتفعّل (branch_scope: 0 مشترك) */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchIsolationScope());

        static::creating(function ($model) {
            if (! $model->branch_scope) {
                $scope = BranchContext::get()->newScope();
                if ($scope) {
                    $model->branch_scope = $scope;
                    $model->branch_id = $scope;
                }
            }
            $model->branch_scope = (int) ($model->branch_scope ?? 0);
        });
        static::saving(function ($model) {
            // branch_id و branch_scope دايماً متطابقين
            $model->branch_id = $model->branch_scope ?: null;
        });
    }
}

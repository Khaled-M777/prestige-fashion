<?php

namespace App\Models\Scopes;

use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** بيقصر السجلات على الفرع الحالي + المشترك (لما فصل الفروع مفعّل) */
class BranchIsolationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $b = BranchContext::get()->branch();
        if ($b) {
            $builder->whereIn($model->qualifyColumn('branch_scope'), [0, $b]);
        }
    }
}

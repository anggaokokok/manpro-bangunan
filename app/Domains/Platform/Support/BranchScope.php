<?php

namespace App\Domains\Platform\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use ReflectionProperty;

class BranchScope implements Scope
{
    /**
     * Saring company_id bila konteks company ada, dan branch_id bila
     * konteks branch ada. Konteks null berarti tanpa filter.
     *
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (! $this->isBranchScoped($model)) {
            return;
        }

        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);
        $table = $model->getTable();

        if ($context->companyId() !== null) {
            $builder->where($table.'.company_id', $context->companyId());
        }

        if ($context->branchId() !== null) {
            $builder->where($table.'.branch_id', $context->branchId());
        }
    }

    private function isBranchScoped(Model $model): bool
    {
        if (! property_exists($model, 'branchScoped')) {
            return false;
        }

        $property = new ReflectionProperty($model, 'branchScoped');
        $property->setAccessible(true);

        return (bool) $property->getValue($model);
    }
}

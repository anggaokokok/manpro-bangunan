<?php

namespace App\Domains\Platform\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;

trait HasCompanyBranch
{
    protected static function bootHasCompanyBranch(): void
    {
        static::creating(static function (Model $model): void {
            /** @var CompanyContext $context */
            $context = app(CompanyContext::class);

            if (
                $context->companyId() !== null
                && $model->getAttribute('company_id') === null
                && Schema::hasColumn($model->getTable(), 'company_id')
            ) {
                $model->setAttribute('company_id', $context->companyId());
            }

            if (
                $context->branchId() !== null
                && $model->getAttribute('branch_id') === null
                && Schema::hasColumn($model->getTable(), 'branch_id')
            ) {
                $model->setAttribute('branch_id', $context->branchId());
            }
        });

        $instance = new static;

        if (property_exists($instance, 'branchScoped')) {
            $property = new ReflectionProperty($instance, 'branchScoped');
            $property->setAccessible(true);

            if ((bool) $property->getValue($instance)) {
                static::addGlobalScope(new BranchScope);
            }
        }
    }
}

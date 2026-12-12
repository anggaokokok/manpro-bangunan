<?php

namespace Tests;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function useCompanyContext(User $user): void
    {
        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);

        $companyId = $user->getAttribute('company_id');
        $branchId = $user->getAttribute('branch_id');

        $context->set(
            $companyId !== null ? (int) $companyId : null,
            $branchId !== null ? (int) $branchId : null,
            (int) $user->getAuthIdentifier(),
        );
    }
}

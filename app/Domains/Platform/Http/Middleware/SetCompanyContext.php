<?php

namespace App\Domains\Platform\Http\Middleware;

use App\Domains\Platform\Support\CompanyContext;
use Closure;
use Illuminate\Http\Request;

class SetCompanyContext
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if ($user !== null) {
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

        return $next($request);
    }
}

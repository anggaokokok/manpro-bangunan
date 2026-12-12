<?php

namespace Tests\Fixtures;

use App\Domains\Platform\Support\HasCompanyBranch;
use Illuminate\Database\Eloquent\Model;

class ScopedStub extends Model
{
    use HasCompanyBranch;

    protected bool $branchScoped = true;

    protected $table = 'scoped_stubs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
    ];
}

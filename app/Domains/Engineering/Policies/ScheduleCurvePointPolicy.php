<?php

namespace App\Domains\Engineering\Policies;

use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;

/**
 * Policy ScheduleCurvePoint: read-only by design. Baca digerbang
 * engineering.schedule-curves.view dengan scope lenient
 * (withinReadScope terhadap baris untuk view); tidak ada ability
 * create/update/delete — snapshot kurva hanya ditulis lewat
 * ScheduleCurveService::generateForRevision (aksi generate pada
 * RabRevisionResource), bukan dari resource ini.
 */
class ScheduleCurvePointPolicy
{
    use ChecksCompanyBranch;

    public function viewAny(User $user): bool
    {
        return $user->can('engineering.schedule-curves.view');
    }

    public function view(User $user, ScheduleCurvePoint $point): bool
    {
        return $user->can('engineering.schedule-curves.view') && $this->withinReadScope($user, $point);
    }
}

<?php

namespace App\Domains\Platform\Approvals\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Filament\Resources\ApprovalDelegationResource;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Approvals\Services\ApprovalDelegationService;
use DateTimeImmutable;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateApprovalDelegation extends CreateRecord
{
    protected static string $resource = ApprovalDelegationResource::class;

    /**
     * Satu-satunya pembuat delegasi adalah
     * ApprovalDelegationService::grant (validasi jendela waktu dan
     * delegator != delegate tidak dapat dilewati dari UI).
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ApprovalDelegationResource::forceScopeForBoundActor($data, $actor);
        }

        $validFrom = $data['valid_from'] instanceof DateTimeImmutable
            ? $data['valid_from']
            : new DateTimeImmutable((string) $data['valid_from']);
        $validTo = $data['valid_to'] instanceof DateTimeImmutable
            ? $data['valid_to']
            : new DateTimeImmutable((string) $data['valid_to']);

        /** @var ApprovalDelegation */
        return app(ApprovalDelegationService::class)->grant(
            (int) $data['company_id'],
            (int) $data['delegator_id'],
            (int) $data['delegate_id'],
            $validFrom,
            $validTo,
        );
    }
}

<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\ContractAmendmentResource;
use App\Domains\Contract\Services\ContractAmendmentService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

class CreateContractAmendment extends CreateRecord
{
    protected static string $resource = ContractAmendmentResource::class;

    /**
     * Satu-satunya pembuat adendum dari UI:
     * handleRecordCreation memanggil
     * ContractAmendmentService::createFromVariation (nomor dari
     * numbering tipe amendment; amendment Draft + revisi salinan
     * Draft dalam satu transaksi). Nilai form tidak pernah diisi
     * langsung ke model dan tidak ada keputusan approval di sini.
     * DomainException bisnis dipetakan menjadi validation error form.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(ContractAmendmentService::class)->createFromVariation(
                (int) $data['contract_id'],
                (int) $data['source_rab_revision_id'],
                $data,
                $actor,
            );
        } catch (AuthorizationException) {
            abort(403);
        } catch (DomainException $e) {
            throw ContractAmendmentResource::mapDomainExceptionToValidation($e);
        }
    }
}

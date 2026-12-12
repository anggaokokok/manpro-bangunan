<?php

namespace App\Domains\Engineering\Filament\Resources\Pages;

use App\Domains\Engineering\Filament\Resources\RabItemResource;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRabItem extends CreateRecord
{
    protected static string $resource = RabItemResource::class;

    /**
     * Satu-satunya pembuat item dari UI, bercabang sesuai brief:
     * work_item_id terisi dan unit_price kosong berarti item
     * disalin dari template AHSP (addItemFromWorkItem, harga
     * final-normalized); selain itu item manual (addItem). Kedua
     * jalur adalah method yang sama pada RabRevisionService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $workItemId = $data['work_item_id'] ?? null;
        $unitPrice = $data['unit_price'] ?? null;
        $fromTemplate = $workItemId !== null && $workItemId !== ''
            && ($unitPrice === null || trim((string) $unitPrice) === '');

        try {
            return $fromTemplate
                ? app(RabRevisionService::class)->addItemFromWorkItem(
                    (int) $data['rab_revision_id'],
                    (int) $workItemId,
                    $data,
                    $actor,
                )
                : app(RabRevisionService::class)->addItem(
                    (int) $data['rab_revision_id'],
                    $data,
                    $actor,
                );
        } catch (DomainException $e) {
            throw RabItemResource::mapDomainExceptionToValidation($e);
        }
    }
}

<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\ContractResource;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Services\ContractService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditContract extends EditRecord
{
    protected static string $resource = ContractResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(function (): bool {
                    $record = $this->getRecord();
                    $user = auth()->user();

                    return $record instanceof Contract
                        && $user instanceof User
                        && $user->can('delete', $record);
                }),
        ];
    }

    /**
     * Satu-satunya pengubah kontrak dari UI: handleRecordUpdate
     * memanggil ContractService::update. Field project/number/status
     * tampil disabled pada edit dan tidak ikut diubah service;
     * repeater jaminan hanya tampil pada create.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(ContractService::class)->update((int) $record->getKey(), $data, $actor);
        } catch (DomainException $e) {
            throw ContractResource::mapDomainExceptionToValidation($e);
        }
    }
}

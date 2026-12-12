<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\MaterialResource;
use App\Domains\Master\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMaterial extends EditRecord
{
    protected static string $resource = MaterialResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * Form edit tidak menampilkan is_critical sama sekali; kunci itu
     * juga dibuang di sini agar tidak ada jalur edit biasa yang mengubah
     * klasifikasi (hanya aksi tandai-kritis via MaterialService).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = MaterialResource::forceScopeForBoundActor($data, $actor);
        }

        unset($data['is_critical']);

        return $data;
    }
}

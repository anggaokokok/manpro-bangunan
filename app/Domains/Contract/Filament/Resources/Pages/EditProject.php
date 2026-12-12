<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Master\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditProject extends EditRecord
{
    protected static string $resource = ProjectResource::class;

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
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ProjectResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah proyek dari UI: handleRecordUpdate
     * memanggil ProjectService::update. Field status tidak tampil
     * pada form edit — transisi status hanya lewat aksi
     * Aktifkan/Tutup service.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $data = ProjectResource::forceScopeForBoundActor($data, $actor);

        return app(ProjectService::class)->update((int) $record->getKey(), $data, $actor);
    }
}

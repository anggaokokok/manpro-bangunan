<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\ProjectResource;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Master\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateProject extends CreateRecord
{
    protected static string $resource = ProjectResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = ProjectResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pembuat proyek dari UI: handleRecordCreation
     * memanggil ProjectService::create, yang memeriksa scope strict
     * aktor serta scope client/PM/currency/tanggal.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $data = ProjectResource::forceScopeForBoundActor($data, $actor);

        return app(ProjectService::class)->create($data, $actor);
    }
}

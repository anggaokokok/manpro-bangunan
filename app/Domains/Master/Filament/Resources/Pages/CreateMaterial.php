<?php

namespace App\Domains\Master\Filament\Resources\Pages;

use App\Domains\Master\Filament\Resources\MaterialResource;
use App\Domains\Master\Models\User;
use App\Domains\Master\Services\MaterialService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateMaterial extends CreateRecord
{
    protected static string $resource = MaterialResource::class;

    /**
     * Hanya memaksa scope aktor terikat. Pembuatan TIDAK dilakukan di
     * sini: memanggil createMaterial dari mutate berisiko record dibuat
     * dua kali (service membuat, lalu Filament membuat lagi).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = MaterialResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pembuat material dari UI: handleRecordCreation
     * memanggil MaterialService::createMaterial, yang memvalidasi
     * kehadiran eksplisit is_critical dan mengisi klasifikasinya.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $data = MaterialResource::forceScopeForBoundActor($data, $actor);

        return app(MaterialService::class)->createMaterial($data, $actor);
    }
}

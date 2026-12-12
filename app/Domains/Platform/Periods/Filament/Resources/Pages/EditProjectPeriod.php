<?php

namespace App\Domains\Platform\Periods\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Platform\Periods\Filament\Resources\ProjectPeriodResource;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProjectPeriod extends EditRecord
{
    protected static string $resource = ProjectPeriodResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            // Halaman edit hanya terjangkau untuk Open (policy update);
            // header delete disembunyikan untuk Closed agar tidak ada
            // jalur hapus periode tertutup dari halaman ini.
            DeleteAction::make()
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof ProjectPeriod
                        && $record->status === ProjectPeriod::STATUS_OPEN;
                }),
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
            $data = ProjectPeriodResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }
}

<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\StockOpnameResource;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Services\StockOpnameService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit opname hanya untuk Draft: mount menolak record
 * non-Draft (403), dan handleRecordUpdate memanggil
 * StockOpnameService::replaceLines yang mengganti seluruh baris
 * (header tidak berubah lewat jalur ini — field header tampil
 * disabled pada form). State repeater `lines` diisi dari baris
 * tersimpan lewat mutateFormDataBeforeFill karena repeater form
 * bukan repeater relasi.
 */
class EditStockOpname extends EditRecord
{
    protected static string $resource = StockOpnameResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof StockOpname || $current->status !== StockOpname::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $current = $this->getRecord();

        if ($current instanceof StockOpname) {
            $data['lines'] = $current->lines->map(static fn ($line): array => [
                'material_id' => $line->material_id,
                'rab_item_id' => $line->rab_item_id,
                'currency_code' => (string) $line->currency_code,
                'counted_quantity' => (string) $line->counted_quantity,
            ])->all();
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah baris opname dari UI:
     * handleRecordUpdate memanggil StockOpnameService::
     * replaceLines; service memeriksa ulang scope strict/Closed/
     * Draft/baris sebelum menulis apa pun.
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
            return app(StockOpnameService::class)->replaceLines(
                (int) $record->getKey(),
                StockOpnameResource::mapFormLines($data['lines'] ?? []),
                $actor,
            );
        } catch (DomainException $e) {
            throw StockOpnameResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'lines' => ['Baris opname tidak ditemukan.'],
            ]);
        }
    }
}

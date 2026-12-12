<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\PurchaseRequestResource;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Services\PurchaseRequestService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit MRQ hanya untuk Draft: mount menolak record
 * non-Draft (403), dan handleRecordUpdate memanggil
 * PurchaseRequestService::updateDraft yang mengganti seluruh
 * baris (proyek header tidak berubah, nomor tidak berubah).
 * State repeater `lines` diisi dari baris tersimpan lewat
 * mutateFormDataBeforeFill karena repeater form bukan repeater
 * relasi.
 */
class EditPurchaseRequest extends EditRecord
{
    protected static string $resource = PurchaseRequestResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof PurchaseRequest || $current->status !== PurchaseRequest::STATUS_DRAFT) {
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

        if ($current instanceof PurchaseRequest) {
            $data['lines'] = $current->lines->map(static fn ($line): array => [
                'material_id' => $line->material_id,
                'rab_item_id' => $line->rab_item_id,
                'quantity' => (string) $line->quantity,
                'required_date' => $line->required_date?->format('Y-m-d'),
                'notes' => $line->notes,
            ])->all();
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah MRQ dari UI: handleRecordUpdate
     * memanggil PurchaseRequestService::updateDraft. Field
     * proyek tampil disabled pada edit dan tidak ikut diubah
     * service.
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
            return app(PurchaseRequestService::class)->updateDraft((int) $record->getKey(), [
                'notes' => $data['notes'] ?? null,
                'lines' => PurchaseRequestResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw PurchaseRequestResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'lines' => ['Baris MRQ tidak ditemukan.'],
            ]);
        }
    }
}

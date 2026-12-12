<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\GoodsReceiptResource;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Services\GoodsReceiptService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit penerimaan hanya untuk Draft: mount menolak
 * record non-Draft (403), dan handleRecordUpdate memanggil
 * GoodsReceiptService::replaceLines yang mengganti seluruh baris
 * (header tidak berubah lewat jalur ini — field header tampil
 * disabled pada form). State repeater `lines` diisi dari baris
 * tersimpan lewat mutateFormDataBeforeFill karena repeater form
 * bukan repeater relasi.
 */
class EditGoodsReceipt extends EditRecord
{
    protected static string $resource = GoodsReceiptResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof GoodsReceipt || $current->status !== GoodsReceipt::STATUS_DRAFT) {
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

        if ($current instanceof GoodsReceipt) {
            $data['lines'] = $current->lines->map(static fn ($line): array => [
                'purchase_order_line_id' => $line->purchase_order_line_id,
                'quantity' => (string) $line->quantity,
            ])->all();
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah baris penerimaan dari UI:
     * handleRecordUpdate memanggil GoodsReceiptService::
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
            return app(GoodsReceiptService::class)->replaceLines(
                (int) $record->getKey(),
                GoodsReceiptResource::mapFormLines($data['lines'] ?? []),
                $actor,
            );
        } catch (DomainException $e) {
            throw GoodsReceiptResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'lines' => ['Baris penerimaan tidak ditemukan.'],
            ]);
        }
    }
}

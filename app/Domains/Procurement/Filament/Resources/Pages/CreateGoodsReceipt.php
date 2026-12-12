<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\GoodsReceiptResource;
use App\Domains\Procurement\Services\GoodsReceiptService;
use DateTimeInterface;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateGoodsReceipt extends CreateRecord
{
    protected static string $resource = GoodsReceiptResource::class;

    /**
     * Satu-satunya pembuat penerimaan Draft dari UI:
     * handleRecordCreation memanggil GoodsReceiptService::createDraft;
     * service memeriksa ulang scope strict/Closed/type PO/baris
     * sebelum menulis apa pun. Nilai form tidak pernah diisi
     * langsung ke model.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(GoodsReceiptService::class)->createDraft([
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'received_date' => static::normalizeFormDate($data['received_date'] ?? null),
                'delivery_note_no' => $data['delivery_note_no'] ?? null,
                'notes' => $data['notes'] ?? null,
                'lines' => GoodsReceiptResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw GoodsReceiptResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // PO terarsip atau tidak ada: lookup service menolak
            // sebelum menulis apa pun; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'purchase_order_id' => ['PO tidak ditemukan.'],
            ]);
        }
    }

    /**
     * Nilai DatePicker form dapat berupa string Y-m-d atau
     * instance tanggal; service menerima keduanya lewat parse
     * ketat, di sini dinormalisasi ke string Y-m-d bila perlu.
     */
    private static function normalizeFormDate(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }
}

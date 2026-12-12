<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\PurchaseOrderResource;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Services\PurchaseOrderService;
use DateTimeInterface;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreatePurchaseOrder extends CreateRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    /**
     * Satu-satunya pembuat PO dari UI: handleRecordCreation
     * memanggil PurchaseOrderService::createDraft untuk type
     * material (default) dan `createSubcontractorDraft` untuk
     * type subcontractor (pola form dua-jenis pada resource).
     * Repeater `lines` pada form diteruskan lewat
     * mapFormLines sebagai daftar baris; service memeriksa
     * ulang scope/Closed/baris dan guard kumulatif sebelum
     * tulis apa pun. Nilai form tidak pernah diisi langsung
     * ke model.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $isSubcontractor = ($data['type'] ?? PurchaseOrder::TYPE_MATERIAL) === PurchaseOrder::TYPE_SUBCONTRACTOR;

        try {
            if ($isSubcontractor) {
                return app(PurchaseOrderService::class)->createSubcontractorDraft([
                    'project_id' => $data['project_id'] ?? null,
                    'subcontractor_id' => $data['subcontractor_id'] ?? null,
                    'contract_id' => $data['contract_id'] ?? null,
                    'currency_code' => $data['currency_code'] ?? null,
                    'order_date' => static::normalizeFormDate($data['order_date'] ?? null),
                    'notes' => $data['notes'] ?? null,
                    'lines' => PurchaseOrderResource::mapFormLines($data['lines'] ?? [], true),
                ], $actor);
            }

            return app(PurchaseOrderService::class)->createDraft([
                'project_id' => $data['project_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'contract_id' => $data['contract_id'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'order_date' => static::normalizeFormDate($data['order_date'] ?? null),
                'notes' => $data['notes'] ?? null,
                'lines' => PurchaseOrderResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw PurchaseOrderResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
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

<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\PurchaseOrderResource;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Services\PurchaseOrderService;
use DateTimeInterface;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit PO hanya untuk Draft: mount menolak record
 * non-Draft (403), dan handleRecordUpdate memanggil
 * PurchaseOrderService::updateDraftLines yang mengganti header
 * terpilih + seluruh baris (proyek header tidak berubah).
 * State repeater `lines` diisi dari baris tersimpan lewat
 * mutateFormDataBeforeFill karena repeater form bukan repeater
 * relasi; field `total_amount` menampilkan total turunan
 * `totalAmount()` tersimpan.
 */
class EditPurchaseOrder extends EditRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof PurchaseOrder || $current->status !== PurchaseOrder::STATUS_DRAFT) {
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

        if ($current instanceof PurchaseOrder) {
            $data['lines'] = $current->lines->map(static fn ($line): array => [
                'material_id' => $line->material_id,
                'rab_item_id' => $line->rab_item_id,
                'purchase_request_line_id' => $line->purchase_request_line_id,
                'quantity' => (string) $line->quantity,
                'unit_price' => (string) $line->unit_price,
            ])->all();
            $data['total_amount'] = $current->totalAmount();
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah PO dari UI: handleRecordUpdate
     * memanggil PurchaseOrderService::updateDraftLines dengan
     * payload pihak berdasar type tersimpan record (supplier
     * untuk material, subcontractor untuk subkon — payload
     * form tidak dapat mengubah type). Field proyek dan type
     * tampil disabled pada edit dan tidak ikut diubah service.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $orderDate = $data['order_date'] ?? null;

        if ($orderDate instanceof DateTimeInterface) {
            $orderDate = $orderDate->format('Y-m-d');
        }

        $isSubcontractor = $record instanceof PurchaseOrder
            && $record->type === PurchaseOrder::TYPE_SUBCONTRACTOR;

        try {
            return app(PurchaseOrderService::class)->updateDraftLines((int) $record->getKey(), $isSubcontractor ? [
                'subcontractor_id' => $data['subcontractor_id'] ?? null,
                'contract_id' => $data['contract_id'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'order_date' => $orderDate,
                'notes' => $data['notes'] ?? null,
                'lines' => PurchaseOrderResource::mapFormLines($data['lines'] ?? [], true),
            ] : [
                'supplier_id' => $data['supplier_id'] ?? null,
                'contract_id' => $data['contract_id'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'order_date' => $orderDate,
                'notes' => $data['notes'] ?? null,
                'lines' => PurchaseOrderResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw PurchaseOrderResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'lines' => ['Baris PO tidak ditemukan.'],
            ]);
        }
    }
}

<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\InvoiceResource;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Halaman edit termin hanya untuk Draft: mount menolak record
 * non-Draft (403), dan handleRecordUpdate memanggil
 * InvoiceService::updateDraft yang hanya mengubah tanggal
 * invoice, info faktur pajak, dan notes — opname, kontrak,
 * snapshot keuangan, dan seluruh baris tidak dapat diubah
 * lewat halaman ini.
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof Invoice || $current->status !== Invoice::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(InvoiceService::class)->updateDraft((int) $record->getKey(), [
                'invoice_date' => InvoiceResource::normalizeFormDate($data['invoice_date'] ?? null),
                'tax_invoice_number' => $data['tax_invoice_number'] ?? null,
                'tax_invoice_date' => InvoiceResource::normalizeFormDate($data['tax_invoice_date'] ?? null),
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw InvoiceResource::mapDomainExceptionToValidation($e);
        }
    }
}

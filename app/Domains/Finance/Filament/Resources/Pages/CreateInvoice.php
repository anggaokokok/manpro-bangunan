<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\InvoiceResource;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat Draft termin dari UI: handleRecordCreation
 * memanggil InvoiceService::createDraft. Nilai form tidak pernah
 * diisi langsung ke model — nominal diturunkan service dari
 * progres Approved kumulatif opname pemicu, dan Draft terbit
 * tanpa nomor. Service memeriksa ulang scope strict, proyek
 * bukan Closed, opname Approved, kontrak ada, tanggal ketat, dan
 * seluruh penjaga kumulatif sebelum menulis apa pun.
 */
class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(InvoiceService::class)->createDraft([
                'opname_period_id' => $data['opname_period_id'] ?? null,
                'invoice_date' => InvoiceResource::normalizeFormDate($data['invoice_date'] ?? null),
                'tax_invoice_number' => $data['tax_invoice_number'] ?? null,
                'tax_invoice_date' => InvoiceResource::normalizeFormDate($data['tax_invoice_date'] ?? null),
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw InvoiceResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Opname terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error field,
            // bukan 404.
            throw ValidationException::withMessages([
                'opname_period_id' => ['Opname pemicu tidak ditemukan.'],
            ]);
        }
    }
}

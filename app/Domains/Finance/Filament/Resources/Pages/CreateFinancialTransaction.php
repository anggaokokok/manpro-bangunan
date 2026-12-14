<?php

namespace App\Domains\Finance\Filament\Resources\Pages;

use App\Domains\Finance\Filament\Resources\FinancialTransactionResource;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat kas manual dari UI: halaman create
 * memanggil FinancialTransactionService::createManual.
 * Nilai form tidak pernah diisi langsung ke model; service
 * memeriksa ulang scope strict, proyek bukan Closed,
 * kategori manual, tanggal ketat, nominal unsigned, periode
 * Open, usability RabItem/PO, dan snapshot kurs sebelum
 * tulis. Field sistem tidak punya permukaan form di sini.
 */
class CreateFinancialTransaction extends CreateRecord
{
    protected static string $resource = FinancialTransactionResource::class;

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
            return app(FinancialTransactionService::class)->createManual([
                'project_id' => $data['project_id'] ?? null,
                'transaction_date' => FinancialTransactionResource::normalizeFormDate($data['transaction_date'] ?? null),
                'category' => $data['category'] ?? null,
                'amount' => isset($data['amount']) && is_scalar($data['amount'])
                    ? trim((string) $data['amount'])
                    : ($data['amount'] ?? null),
                'currency_code' => $data['currency_code'] ?? null,
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'counterparty_name' => $data['counterparty_name'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw FinancialTransactionResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error field,
            // bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}

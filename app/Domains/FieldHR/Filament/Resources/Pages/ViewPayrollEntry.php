<?php

namespace App\Domains\FieldHR\Filament\Resources\Pages;

use App\Domains\FieldHR\Filament\Resources\PayrollEntryResource;
use App\Domains\FieldHR\Models\PayrollEntry;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view payroll: infolist proyeksi baca dari
 * PayrollEntryResource::infolist (termasuk kolom status
 * pelunasan Task 6) dengan aksi header `pay` untuk payroll
 * Open|PartiallyPaid oleh pemegang permission
 * `finance.financial-transactions.create`, memanggil
 * FinancialTransactionService::payPayroll lewat
 * PayrollEntryResource::runPay — pola yang sama dengan aksi
 * tabel di daftar. Transisi pembayaran bukan edit record:
 * service kas memeriksa ulang scope strict/status/periode/
 * plafon.
 */
class ViewPayrollEntry extends ViewRecord
{
    protected static string $resource = PayrollEntryResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('pay')
                ->label('Bayar upah')
                ->color('success')
                ->form(PayrollEntryResource::payFormComponents())
                ->visible(fn (): bool => $this->record instanceof PayrollEntry
                    && PayrollEntryResource::canPay($this->record))
                ->action(function (array $data): void {
                    if ($this->record instanceof PayrollEntry) {
                        PayrollEntryResource::runPay($this->record, $data);
                    }
                }),
        ];
    }
}

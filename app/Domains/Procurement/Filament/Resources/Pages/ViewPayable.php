<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Procurement\Filament\Resources\PayableResource;
use App\Domains\Procurement\Models\Payable;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

/**
 * Halaman view hutang: infolist proyeksi baca dari
 * PayableResource::infolist dengan aksi header `pay` (Task 5)
 * untuk payable Open|PartiallyPaid oleh pemegang permission
 * `finance.financial-transactions.create`, memanggil
 * FinancialTransactionService::payPayable lewat
 * PayableResource::runPay — pola yang sama dengan aksi tabel
 * di daftar. Transisi pembayaran bukan edit record: service
 * kas memeriksa ulang scope strict/status/periode/plafon.
 */
class ViewPayable extends ViewRecord
{
    protected static string $resource = PayableResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('pay')
                ->label('Bayar hutang')
                ->color('success')
                ->form(PayableResource::payFormComponents())
                ->visible(fn (): bool => $this->record instanceof Payable
                    && PayableResource::canPay($this->record))
                ->action(function (array $data): void {
                    if ($this->record instanceof Payable) {
                        PayableResource::runPay($this->record, $data);
                    }
                }),
        ];
    }
}

<?php

namespace App\Domains\FieldHR\Filament\Resources\Pages;

use App\Domains\FieldHR\Filament\Resources\PayrollEntryResource;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreatePayrollEntry extends CreateRecord
{
    protected static string $resource = PayrollEntryResource::class;

    /**
     * Satu-satunya pencatat payroll dari UI:
     * handleRecordCreation memanggil
     * PayrollEntryService::create. Form UI tidak pernah
     * menulis model langsung.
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
            return app(PayrollEntryService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'period_start' => PayrollEntryResource::normalizeFormDate($data['period_start'] ?? null),
                'period_end' => PayrollEntryResource::normalizeFormDate($data['period_end'] ?? null),
                'amount' => isset($data['amount']) && is_scalar($data['amount'])
                    ? trim((string) $data['amount'])
                    : ($data['amount'] ?? null),
                'worker_id' => $data['worker_id'] ?? null,
                'subcontractor_id' => $data['subcontractor_id'] ?? null,
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw PayrollEntryResource::mapDomainExceptionToValidation($e);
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

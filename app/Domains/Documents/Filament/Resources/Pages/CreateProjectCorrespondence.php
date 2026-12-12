<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\ProjectCorrespondenceResource;
use App\Domains\Documents\Services\ProjectCorrespondenceService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class CreateProjectCorrespondence extends CreateRecord
{
    protected static string $resource = ProjectCorrespondenceResource::class;

    /**
     * Satu-satunya pembuat surat dari UI: handleRecordCreation
     * memanggil ProjectCorrespondenceService::create. Nomor surat
     * keluar dialokasikan service (input number form diabaikan
     * untuk arah itu); nomor surat masuk manual diteruskan apa
     * adanya. Service memeriksa ulang scope strict/Closed/field
     * wajib sebelum nomor keluar dialokasikan. Nilai form tidak
     * pernah diisi langsung ke model.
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
            return app(ProjectCorrespondenceService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'direction' => $data['direction'] ?? null,
                'letter_date' => $data['letter_date'] ?? null,
                'subject' => $data['subject'] ?? null,
                'sender_name' => $data['sender_name'] ?? null,
                'recipient_name' => $data['recipient_name'] ?? null,
                'number' => $data['number'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw ProjectCorrespondenceResource::mapDomainExceptionToValidation($e);
        } catch (QueryException $e) {
            // Backstop ruling C-17 untuk race sesudah validasi form:
            // tabrakan unique komposit nomor masuk menjadi error
            // field number, bukan HTTP 500. Kegagalan DB lain
            // diteruskan apa adanya.
            if (str_contains(strtolower($e->getMessage()), 'project_correspondences')) {
                throw ValidationException::withMessages([
                    'number' => ['Nomor surat sudah terdaftar untuk proyek dan arah ini.'],
                ]);
            }

            throw $e;
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum nomor dialokasikan; tampilkan sebagai error
            // field proyek, bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}

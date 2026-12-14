<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\Concerns\AttachesQualityEvidence;
use App\Domains\Quality\Filament\Resources\QualityInspectionResource;
use App\Domains\Quality\Services\QualityInspectionService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateQualityInspection extends CreateRecord
{
    use AttachesQualityEvidence;

    protected static string $resource = QualityInspectionResource::class;

    /**
     * Satu-satunya pembuat inspeksi mutu dari UI:
     * handleRecordCreation memanggil
     * QualityInspectionService::create, lalu trait
     * AttachesQualityEvidence melampirkan berkas berita acara
     * (`signed_minutes`) dan bukti lain (`other`) terisi
     * (masing-masing opsional pada Draft) lewat
     * QualityInspectionService::attachEvidence. Form UI tidak
     * pernah menulis model langsung, dan file_path lampiran
     * selalu kunci kanonis hasil storeFile() di service — bukan
     * path temp FileUpload. Temp upload dibersihkan trait di
     * finally sesudah inspeksi + seluruh attach selesai (atau
     * gagal — pola CreateProgressEntry); cleanup kunci kanonis
     * bila attach() di service gagal adalah tanggung jawab
     * QualityInspectionService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $evidenceFiles = $this->resolveEvidenceFiles($data);

        try {
            try {
                $inspection = app(QualityInspectionService::class)->create([
                    'rab_item_id' => $data['rab_item_id'] ?? null,
                    'progress_entry_id' => $data['progress_entry_id'] ?? null,
                    'inspection_type' => $data['inspection_type'] ?? null,
                    'inspection_date' => QualityInspectionResource::normalizeFormDate($data['inspection_date'] ?? null),
                    'requested_by' => $data['requested_by'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (DomainException $e) {
                throw QualityInspectionResource::mapDomainExceptionToValidation($e);
            } catch (ModelNotFoundException) {
                // Proyek RabItem terarsip atau tidak ada: lookup
                // service menolak sebelum tulis apa pun; tampilkan
                // sebagai error field, bukan 404.
                throw ValidationException::withMessages([
                    'rab_item_id' => ['Item RAB tidak ditemukan.'],
                ]);
            }

            $this->attachEvidenceFiles($inspection, $evidenceFiles, $actor);

            return $inspection;
        } finally {
            $this->cleanupEvidenceTemps($evidenceFiles);
        }
    }
}

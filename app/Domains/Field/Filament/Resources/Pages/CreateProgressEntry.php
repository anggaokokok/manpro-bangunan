<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\Pages\Concerns\AttachesProgressEvidence;
use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateProgressEntry extends CreateRecord
{
    use AttachesProgressEvidence;

    protected static string $resource = ProgressEntryResource::class;

    /**
     * Satu-satunya pembuat pencatatan progres dari UI:
     * handleRecordCreation memanggil ProgressEntryService::create,
     * lalu trait AttachesProgressEvidence melampirkan berkas
     * bukti terisi (masing-masing opsional pada Draft) lewat
     * ProgressEvidenceService::attachEvidence. Form UI tidak
     * pernah mengirim `client_uuid` (milik sinkronisasi
     * Task 6), tidak pernah menulis model langsung, dan
     * file_path lampiran selalu kunci kanonis hasil
     * storeFile() di service — bukan path temp FileUpload.
     * Temp upload dibersihkan trait di finally sesudah entry +
     * seluruh attach selesai (atau gagal — pola
     * CreateShopDrawing); cleanup kunci kanonis bila attach()
     * di service gagal adalah tanggung jawab
     * ProgressEvidenceService.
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
                $entry = app(ProgressEntryService::class)->create([
                    'daily_report_id' => $data['daily_report_id'] ?? null,
                    'rab_item_id' => $data['rab_item_id'] ?? null,
                    'progress_date' => ProgressEntryResource::normalizeFormDate($data['progress_date'] ?? null),
                    'period_volume' => $data['period_volume'] ?? null,
                    'measured_by' => $data['measured_by'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (DomainException $e) {
                throw ProgressEntryResource::mapDomainExceptionToValidation($e);
            } catch (ModelNotFoundException) {
                // Proyek laporan terarsip atau tidak ada: lookup
                // service menolak sebelum tulis apa pun; tampilkan
                // sebagai error field, bukan 404.
                throw ValidationException::withMessages([
                    'daily_report_id' => ['Laporan harian tidak ditemukan.'],
                ]);
            }

            $this->attachEvidenceFiles($entry, $evidenceFiles, $actor);

            return $entry;
        } finally {
            $this->cleanupEvidenceTemps($evidenceFiles);
        }
    }
}

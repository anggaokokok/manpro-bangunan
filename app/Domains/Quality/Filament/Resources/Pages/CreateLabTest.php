<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\LabTestResource;
use App\Domains\Quality\Filament\Resources\Pages\Concerns\AttachesLabResult;
use App\Domains\Quality\Services\LabTestService;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateLabTest extends CreateRecord
{
    use AttachesLabResult;

    protected static string $resource = LabTestResource::class;

    /**
     * Satu-satunya pembuat uji lab dari UI: handleRecordCreation
     * memanggil LabTestService::create, lalu trait
     * AttachesLabResult melampirkan berkas hasil lab (`lab_result`,
     * opsional pada Draft) lewat LabTestService::attachResult.
     * Form UI tidak pernah menulis model langsung, dan file_path
     * lampiran selalu kunci kanonis hasil storeFile() di service —
     * bukan path temp FileUpload. Temp upload dibersihkan trait di
     * finally sesudah uji + attach selesai (atau gagal — pola
     * CreateQualityInspection); cleanup kunci kanonis bila attach()
     * di service gagal adalah tanggung jawab LabTestService.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $resultFile = $this->resolveResultFile($data);

        try {
            try {
                $labTest = app(LabTestService::class)->create([
                    'rab_item_id' => $data['rab_item_id'] ?? null,
                    'progress_entry_id' => $data['progress_entry_id'] ?? null,
                    'test_type' => $data['test_type'] ?? null,
                    'sample_date' => LabTestResource::normalizeFormDate($data['sample_date'] ?? null),
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (DomainException $e) {
                throw LabTestResource::mapDomainExceptionToValidation($e);
            } catch (ModelNotFoundException) {
                // Proyek RabItem terarsip atau tidak ada: lookup
                // service menolak sebelum tulis apa pun; tampilkan
                // sebagai error field, bukan 404.
                throw ValidationException::withMessages([
                    'rab_item_id' => ['Item RAB tidak ditemukan.'],
                ]);
            }

            $this->attachResultFile($labTest, $resultFile, $actor);

            return $labTest;
        } finally {
            $this->cleanupResultTemps($resultFile);
        }
    }
}

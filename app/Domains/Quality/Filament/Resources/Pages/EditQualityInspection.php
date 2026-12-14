<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\Pages\Concerns\AttachesQualityEvidence;
use App\Domains\Quality\Filament\Resources\QualityInspectionResource;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Services\QualityInspectionService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit inspeksi mutu hanya untuk Draft: mount menolak
 * record non-Draft (403), dan handleRecordUpdate memanggil
 * QualityInspectionService::updateDraft. Item dan entry boleh
 * berpindah selama validasi pasangan baru lolos di service.
 * Field berkas berita acara & bukti masing-masing opsional:
 * trait AttachesQualityEvidence melampirkan berkas terisi
 * lewat QualityInspectionService::attachEvidence sesudah
 * inspeksi tersimpan; berkas kosong tidak menyentuh bukti yang
 * sudah ada.
 */
class EditQualityInspection extends EditRecord
{
    use AttachesQualityEvidence;

    protected static string $resource = QualityInspectionResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof QualityInspection || $current->status !== QualityInspection::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * Satu-satunya pengubah inspeksi Draft dari UI:
     * handleRecordUpdate memanggil
     * QualityInspectionService::updateDraft, lalu trait bersama
     * melampirkan berkas bukti terisi. Nilai form tidak pernah
     * diisi langsung ke model.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $evidenceFiles = $this->resolveEvidenceFiles($data);

        try {
            try {
                $inspection = app(QualityInspectionService::class)->updateDraft((int) $record->getKey(), [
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
                throw ValidationException::withMessages([
                    'rab_item_id' => ['Data inspeksi tidak ditemukan.'],
                ]);
            }

            $this->attachEvidenceFiles($inspection, $evidenceFiles, $actor);

            return $inspection;
        } finally {
            $this->cleanupEvidenceTemps($evidenceFiles);
        }
    }
}

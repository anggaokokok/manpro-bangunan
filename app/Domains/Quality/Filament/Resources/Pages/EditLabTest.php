<?php

namespace App\Domains\Quality\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Quality\Filament\Resources\LabTestResource;
use App\Domains\Quality\Filament\Resources\Pages\Concerns\AttachesLabResult;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Services\LabTestService;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit uji lab hanya untuk Draft: mount menolak record
 * non-Draft (403), dan handleRecordUpdate memanggil
 * LabTestService::updateDraft. Item dan entry boleh berpindah
 * selama validasi pasangan baru lolos di service. Field berkas
 * hasil lab opsional: trait AttachesLabResult melampirkan berkas
 * terisi lewat LabTestService::attachResult sesudah uji tersimpan;
 * berkas kosong tidak menyentuh bukti yang sudah ada.
 */
class EditLabTest extends EditRecord
{
    use AttachesLabResult;

    protected static string $resource = LabTestResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof LabTest || $current->status !== LabTest::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * Satu-satunya pengubah uji Draft dari UI: handleRecordUpdate
     * memanggil LabTestService::updateDraft, lalu trait bersama
     * melampirkan berkas hasil lab terisi. Nilai form tidak pernah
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

        $resultFile = $this->resolveResultFile($data);

        try {
            try {
                $labTest = app(LabTestService::class)->updateDraft((int) $record->getKey(), [
                    'rab_item_id' => $data['rab_item_id'] ?? null,
                    'progress_entry_id' => $data['progress_entry_id'] ?? null,
                    'test_type' => $data['test_type'] ?? null,
                    'sample_date' => LabTestResource::normalizeFormDate($data['sample_date'] ?? null),
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (DomainException $e) {
                throw LabTestResource::mapDomainExceptionToValidation($e);
            } catch (ModelNotFoundException) {
                throw ValidationException::withMessages([
                    'rab_item_id' => ['Data uji lab tidak ditemukan.'],
                ]);
            }

            $this->attachResultFile($labTest, $resultFile, $actor);

            return $labTest;
        } finally {
            $this->cleanupResultTemps($resultFile);
        }
    }
}

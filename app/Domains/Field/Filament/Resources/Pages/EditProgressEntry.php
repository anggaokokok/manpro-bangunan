<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\ProgressEntryResource;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit pencatatan progres hanya untuk Draft: mount
 * menolak record non-Draft (403), dan handleRecordUpdate
 * memanggil ProgressEntryService::updateDraft. Laporan dan
 * item boleh berpindah selama validasi pasangan baru lolos di
 * service. Belum ada field berkas pada task ini (Task 3
 * menambahkannya pada halaman yang sama).
 */
class EditProgressEntry extends EditRecord
{
    protected static string $resource = ProgressEntryResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof ProgressEntry || $current->status !== ProgressEntry::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * Satu-satunya pengubah pencatatan progres dari UI:
     * handleRecordUpdate memanggil
     * ProgressEntryService::updateDraft. Nilai form tidak
     * pernah diisi langsung ke model.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(ProgressEntryService::class)->updateDraft((int) $record->getKey(), [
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
            throw ValidationException::withMessages([
                'daily_report_id' => ['Data progres tidak ditemukan.'],
            ]);
        }
    }
}

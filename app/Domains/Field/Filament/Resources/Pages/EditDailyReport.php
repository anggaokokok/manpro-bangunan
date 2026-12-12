<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\DailyReportResource;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Halaman edit laporan harian hanya untuk Draft: mount menolak
 * record non-Draft (403), dan handleRecordUpdate memanggil
 * DailyReportService::updateDraft yang mengganti seluruh baris
 * (proyek header tidak berubah). State repeater manpower &
 * equipment diisi dari baris tersimpan lewat
 * mutateFormDataBeforeFill karena repeater form bukan repeater
 * relasi.
 */
class EditDailyReport extends EditRecord
{
    protected static string $resource = DailyReportResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $current = $this->getRecord();

        if (! $current instanceof DailyReport || $current->status !== DailyReport::STATUS_DRAFT) {
            abort(403);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $current = $this->getRecord();

        if ($current instanceof DailyReport) {
            $data['manpower_entries'] = $current->manpowerEntries->map(static fn ($entry): array => [
                'worker_id' => $entry->worker_id,
                'subcontractor_id' => $entry->subcontractor_id,
                'headcount' => $entry->headcount,
                'trade' => $entry->trade,
                'notes' => $entry->notes,
            ])->all();

            $data['equipment_entries'] = $current->equipmentEntries->map(static fn ($entry): array => [
                'equipment_id' => $entry->equipment_id,
                'operating_hours' => (string) $entry->operating_hours,
                'notes' => $entry->notes,
            ])->all();
        }

        return $data;
    }

    /**
     * Satu-satunya pengubah laporan harian dari UI:
     * handleRecordUpdate memanggil
     * DailyReportService::updateDraft. Field proyek tampil
     * disabled pada edit dan tidak ikut diubah service.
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
            return app(DailyReportService::class)->updateDraft((int) $record->getKey(), [
                'report_date' => DailyReportResource::normalizeFormDate($data['report_date'] ?? null),
                'weather' => $data['weather'] ?? null,
                'work_summary' => $data['work_summary'] ?? null,
                'obstacles' => $data['obstacles'] ?? null,
                'instructions' => $data['instructions'] ?? null,
                'manpower_entries' => DailyReportResource::mapFormManpower($data['manpower_entries'] ?? []),
                'equipment_entries' => DailyReportResource::mapFormEquipment($data['equipment_entries'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw DailyReportResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages([
                'report_date' => ['Laporan tidak ditemukan.'],
            ]);
        }
    }
}

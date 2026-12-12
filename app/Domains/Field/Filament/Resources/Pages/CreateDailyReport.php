<?php

namespace App\Domains\Field\Filament\Resources\Pages;

use App\Domains\Field\Filament\Resources\DailyReportResource;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateDailyReport extends CreateRecord
{
    protected static string $resource = DailyReportResource::class;

    /**
     * Satu-satunya pembuat laporan harian dari UI:
     * handleRecordCreation memanggil DailyReportService::create.
     * Repeater manpower/equipment diteruskan apa adanya;
     * service memeriksa ulang scope/Closed/baris sebelum tulis
     * apa pun. Form UI tidak pernah mengirim `client_uuid`
     * (milik sinkronisasi Task 6). Nilai form tidak pernah diisi
     * langsung ke model.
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
            return app(DailyReportService::class)->create([
                'project_id' => $data['project_id'] ?? null,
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
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error field,
            // bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }
}

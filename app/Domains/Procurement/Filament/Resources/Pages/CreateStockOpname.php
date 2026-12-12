<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\StockOpnameResource;
use App\Domains\Procurement\Services\StockOpnameService;
use DateTimeInterface;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateStockOpname extends CreateRecord
{
    protected static string $resource = StockOpnameResource::class;

    /**
     * Satu-satunya pembuat opname Draft dari UI:
     * handleRecordCreation memanggil StockOpnameService::createDraft;
     * service memeriksa ulang scope strict/Closed/tanggal/baris dan
     * keunikan opname OPEN sebelum menulis apa pun. Nilai form
     * tidak pernah diisi langsung ke model.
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
            return app(StockOpnameService::class)->createDraft([
                'project_id' => $data['project_id'] ?? null,
                'opname_date' => static::normalizeFormDate($data['opname_date'] ?? null),
                'notes' => $data['notes'] ?? null,
                'lines' => StockOpnameResource::mapFormLines($data['lines'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw StockOpnameResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum menulis apa pun; tampilkan sebagai error
            // field, bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }

    /**
     * Nilai DatePicker form dapat berupa string Y-m-d atau
     * instance tanggal; service menerima keduanya lewat parse
     * ketat, di sini dinormalisasi ke string Y-m-d bila perlu.
     */
    private static function normalizeFormDate(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }
}

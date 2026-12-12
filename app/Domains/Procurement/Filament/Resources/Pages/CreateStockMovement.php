<?php

namespace App\Domains\Procurement\Filament\Resources\Pages;

use App\Domains\Master\Models\User;
use App\Domains\Procurement\Filament\Resources\StockMovementResource;
use App\Domains\Procurement\Services\StockService;
use DateTimeInterface;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat movement dari UI: halaman create keluar
 * manual memanggil StockService::issue. Nilai form tidak pernah
 * diisi langsung ke model; service memeriksa ulang scope strict,
 * proyek bukan Closed, usability material/RabItem, parse ketat
 * tanggal, periode Open, dan kecukupan saldo pool sebelum tulis.
 */
class CreateStockMovement extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            return app(StockService::class)->issue([
                'project_id' => $data['project_id'] ?? null,
                'material_id' => $data['material_id'] ?? null,
                'rab_item_id' => $data['rab_item_id'] ?? null,
                'quantity' => $data['quantity'] ?? null,
                'currency_code' => $data['currency_code'] ?? null,
                'movement_date' => static::normalizeFormDate($data['movement_date'] ?? null),
                'notes' => $data['notes'] ?? null,
            ], $actor);
        } catch (DomainException $e) {
            throw StockMovementResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek terarsip atau tidak ada: lookup service menolak
            // sebelum tulis apa pun; tampilkan sebagai error field,
            // bukan 404.
            throw ValidationException::withMessages([
                'project_id' => ['Proyek tidak ditemukan.'],
            ]);
        }
    }

    /**
     * Nilai DatePicker form dapat berupa string Y-m-d atau instance
     * tanggal; service menerima keduanya lewat parse ketat, di sini
     * dinormalisasi ke string Y-m-d bila perlu.
     */
    private static function normalizeFormDate(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }
}

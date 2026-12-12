<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentTransmittalResource;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CreateDocumentTransmittal extends CreateRecord
{
    protected static string $resource = DocumentTransmittalResource::class;

    /**
     * Satu-satunya pembuat transmittal dari UI: handleRecordCreation
     * memanggil DocumentTransmittalService::create. Repeater
     * opsional `attachment_ids` pada form diteruskan apa adanya
     * sebagai list<int> attachment awal (item repeater
     * ber-kunci `attachment_id` dipetakan ke id int); service
     * memeriksa ulang scope/Closed/para pihak/baris sebelum
     * nomor dialokasikan. Nilai form tidak pernah diisi langsung
     * ke model.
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
            return app(DocumentTransmittalService::class)->create([
                'project_id' => $data['project_id'] ?? null,
                'sender_name' => $data['sender_name'] ?? null,
                'recipient_name' => $data['recipient_name'] ?? null,
                'notes' => $data['notes'] ?? null,
                'attachment_ids' => $this->resolveAttachmentIds($data['attachment_ids'] ?? []),
            ], $actor);
        } catch (DomainException $e) {
            throw DocumentTransmittalResource::mapDomainExceptionToValidation($e);
        } catch (ModelNotFoundException) {
            // Proyek/lampiran terarsip atau tidak ada: lookup service
            // menolak sebelum nomor dialokasikan; tampilkan sebagai
            // error field, bukan 404.
            throw ValidationException::withMessages([
                'attachment_ids' => ['Lampiran tidak ditemukan.'],
            ]);
        }
    }

    /**
     * Petakan state repeater form menjadi list<int> attachment id
     * untuk service. Item kosong (baris repeater tanpa pilihan)
     * dilewati; item non-numerik diteruskan apa adanya agar
     * service yang menolaknya sebagai validation error.
     *
     * @return list<mixed>
     */
    private function resolveAttachmentIds(mixed $rawAttachmentIds): array
    {
        if (! is_array($rawAttachmentIds)) {
            return [];
        }

        $attachmentIds = [];

        foreach (array_values($rawAttachmentIds) as $item) {
            if (is_array($item)) {
                $item = $item['attachment_id'] ?? null;
            }

            if ($item === null || $item === '') {
                continue;
            }

            $attachmentIds[] = is_numeric($item) ? (int) $item : $item;
        }

        return $attachmentIds;
    }
}

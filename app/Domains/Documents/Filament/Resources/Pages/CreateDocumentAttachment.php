<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Platform\Support\MissingCompanyContextException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class CreateDocumentAttachment extends CreateRecord
{
    protected static string $resource = DocumentAttachmentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = DocumentAttachmentResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pembuat baris lampiran dari UI: file disimpan lewat
     * DocumentAttachmentService::storeFile lalu attach() dipanggil;
     * nilai form tidak pernah diisi langsung ke model.
     *
     * Komponen FileUpload Filament telah menyimpan upload ke disk s3
     * sebelum handleRecordCreation pada jalur Livewire normal, sehingga
     * state yang diterima dapat berupa path string di disk s3 — path itu
     * dipakai apa adanya. Bila state masih UploadedFile (jalur mentah),
     * storeFile() yang menulisnya dengan kunci kanonis
     * documents/{company}/{YYYY}/{MM}/{uuid}.{ext}. Pengunggah selalu
     * aktor terautentikasi, bukan nilai form.
     *
     * Aktor platform (company_id null) memilih company pada form; aktor
     * terikat memakai company/branch-nya yang dipaksakan mutate. attach
     * selalu dijalankan dalam konteks hasil resolusi itu (runWith), yang
     * untuk aktor terikat identik dengan CompanyContext middleware panel.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $actorId = (int) $actor->getAuthIdentifier();
        $companyId = $actor->company_id !== null
            ? (int) $actor->company_id
            : (isset($data['company_id']) ? (int) $data['company_id'] : 0);

        if ($companyId <= 0) {
            throw new MissingCompanyContextException;
        }

        $service = app(DocumentAttachmentService::class);
        [$filePath, $originalName, $mimeType, $fileSize] = $this->resolveFilePath($data, $service, $companyId);

        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $projectCode = isset($data['project_code']) && trim((string) $data['project_code']) !== ''
            ? (string) $data['project_code']
            : null;

        $attach = fn (): DocumentAttachment => $service->attach(
            (string) $data['attachable_type'],
            (int) $data['attachable_id'],
            (string) $data['type'],
            $filePath,
            $actorId,
            isset($data['issuer']) ? (string) $data['issuer'] : null,
            $projectCode,
            $branchId,
            isset($data['project_id']) ? (int) $data['project_id'] : null,
        );

        $record = app(CompanyContext::class)->runWith($companyId, $branchId, $actorId, $attach);

        // Metadata tampilan dari upload adalah bagian dari pembuatan yang
        // sama: diisi saveQuietly agar tidak menjadi baris audit updated
        // kedua (prinsip satu baris per perubahan bisnis).
        $metadata = array_filter([
            'title' => $data['title'] ?? null,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
        ], static fn ($value): bool => $value !== null && $value !== '');

        if ($metadata !== []) {
            $record->forceFill($metadata);
            $record->saveQuietly();
        }

        return $record;
    }

    /**
     * Normalisasi state FileUpload menjadi kunci s3 + metadata file.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, ?string, ?string, ?int}
     */
    private function resolveFilePath(array $data, DocumentAttachmentService $service, int $companyId): array
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [
                $service->storeFile($rawFile, $companyId),
                $rawFile->getClientOriginalName(),
                $rawFile->getMimeType(),
                $rawFile->getSize() !== false ? (int) $rawFile->getSize() : null,
            ];
        }

        if (is_string($rawFile) && $rawFile !== '') {
            return [$rawFile, basename($rawFile), null, null];
        }

        throw ValidationException::withMessages([
            'file' => ['File bukti wajib diunggah.'],
        ]);
    }
}

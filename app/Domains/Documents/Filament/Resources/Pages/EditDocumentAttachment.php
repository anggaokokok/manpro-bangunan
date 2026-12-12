<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use Filament\Resources\Pages\EditRecord;

class EditDocumentAttachment extends EditRecord
{
    protected static string $resource = DocumentAttachmentResource::class;

    /**
     * Form edit tidak dapat mengubah scope, identitas bukti, maupun
     * field transisi service — defense in depth di luar disabled pada
     * field form: kunci sistem dibuang dari payload sebelum disimpan
     * apa pun sumber state-nya. company_id/branch_id ikut dibuang
     * (bukan dipaksa dari aktor): record mempertahankan scope aslinya,
     * sehingga edit oleh aktor terikat cabang tidak mempersempit baris
     * level-company (branch_id null) menjadi cabang aktor.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        foreach ([
            'company_id',
            'branch_id',
            'file',
            'file_path',
            'attachable_type',
            'attachable_id',
            'type',
            'project_code',
            'status',
            'register_number',
            'revision_number',
            'submitted_at',
            'approved_by',
            'approved_at',
            'rejection_reason',
            'supersedes_id',
            'uploaded_by',
        ] as $systemField) {
            unset($data[$systemField]);
        }

        return $data;
    }
}

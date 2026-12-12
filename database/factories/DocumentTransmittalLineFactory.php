<?php

namespace Database\Factories;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Models\DocumentTransmittalLine;
use App\Domains\Master\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentTransmittalLine>
 */
class DocumentTransmittalLineFactory extends Factory
{
    protected $model = DocumentTransmittalLine::class;

    /**
     * company/transmittal/attachment tidak otomatis se-scope (pola
     * factory line existing): fixture wajib override eksplisit agar
     * ketiganya sejalan dengan header transmittalnya.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'document_transmittal_id' => DocumentTransmittal::factory(),
            'document_attachment_id' => DocumentAttachment::factory(),
            'notes' => null,
        ];
    }
}

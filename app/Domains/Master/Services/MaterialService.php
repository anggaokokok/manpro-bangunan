<?php

namespace App\Domains\Master\Services;

use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\User;
use App\Domains\Master\Policies\MaterialPolicy;
use App\Domains\Platform\Support\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat material dan satu-satunya jalur perubahan
 * klasifikasi kritis. Pembuatan lewat UI berjalan melalui
 * CreateMaterial::handleRecordCreation ke createMaterial (bukan
 * mutateFormDataBeforeCreate), sehingga tidak ada pembuatan ganda.
 */
class MaterialService
{
    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat material dengan klasifikasi is_critical eksplisit.
     *
     * Kunci is_critical yang tidak ada, bernilai null/kosong, atau tidak
     * dapat dinormalisasi menjadi boolean ditolak dengan pesan kanonis
     * pada field is_critical — tidak ada nilai default diam-diam.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException Bila is_critical tidak dinyatakan eksplisit
     */
    public function createMaterial(array $data, User $actor): Material
    {
        if (! array_key_exists('is_critical', $data)
            || $data['is_critical'] === null
            || $data['is_critical'] === ''
        ) {
            throw $this->missingCriticalityException();
        }

        $isCritical = $this->normalizeBoolean($data['is_critical']);

        if ($isCritical === null) {
            throw $this->missingCriticalityException();
        }

        $attributes = array_intersect_key($data, array_flip([
            'company_id',
            'branch_id',
            'code',
            'name',
            'unit_id',
            'category_id',
            'specification',
            'is_active',
        ]));
        $attributes['is_critical'] = $isCritical;

        return Material::create($attributes);
    }

    /**
     * Ubah klasifikasi kritis material.
     *
     * Otorisasi dinilai dengan memanggil MaterialPolicy::updateCriticality
     * secara langsung (bukan lewat Gate), sehingga syarat permission
     * set_criticality, peran Engineering, dan withinScope berlaku apa
     * adanya untuk semua aktor — termasuk Direksi platform. Perubahan
     * hanya atribut is_critical menghasilkan tepat satu baris audit
     * criticality_changed lewat AuditableObserver.
     *
     * Update model dibungkus runWith(company/branch material, aktor
     * eksplisit) mengikuti pola T7/T8: AuditableObserver membaca aktor
     * dan AuditLogger membaca scope dari CompanyContext, sehingga
     * actor_id serta company/branch baris audit adalah aktor yang
     * diotorisasi dan scope material — termasuk bila pemanggil non-HTTP
     * tanpa konteks, atau konteks ambient milik pihak lain. runWith
     * mengembalikan konteks lama di finally.
     *
     * @throws AuthorizationException Bila aktor tidak lolos MaterialPolicy::updateCriticality
     */
    public function updateCriticality(int $materialId, bool $isCritical, User $actor): Material
    {
        // Lookup tanpa global scope konteks ambient: keputusan scope
        // diambil MaterialPolicy berdasarkan aktor eksplisit di sini.
        // Baris terarsip (soft-deleted) tidak dapat diubah klasifikasinya.
        $material = Material::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($materialId);

        if (! (new MaterialPolicy)->updateCriticality($actor, $material)) {
            throw new AuthorizationException('Hanya peran Engineering dengan permission master.materials.set_criticality yang dapat mengubah klasifikasi kritis material.');
        }

        $this->companyContext->runWith(
            (int) $material->company_id,
            $material->branch_id !== null ? (int) $material->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            static function () use ($material, $isCritical): void {
                $material->update(['is_critical' => $isCritical]);
            },
        );

        return $material;
    }

    private function missingCriticalityException(): ValidationException
    {
        return ValidationException::withMessages([
            'is_critical' => ['Klasifikasi kritis/non-kritis material wajib diisi secara eksplisit.'],
        ]);
    }

    /**
     * Normalisasi nilai form/service (bool, 0/1, "0"/"1") menjadi bool;
     * nilai tak dikenal menghasilkan null agar ditolak pemanggil.
     */
    private function normalizeBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return is_bool($normalized) ? $normalized : null;
    }
}

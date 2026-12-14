<?php

namespace App\Domains\Quality\Services;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Domains\Platform\Support\AssertsProjectNotClosed;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Quality\Models\QualityPlan;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pembuat/pengubah dokumen rencana mutu proyek
 * (Task 1 Tahap 6): QualityPlan level proyek dengan RabItem
 * opsional. Tidak ada kolom status, tidak ada efek gate, tidak
 * ada pemeriksaan status revisi RabItem (rencana boleh disusun
 * sebelum revisi approved), dan TIDAK ada ensureOpen — rencana
 * bukan posting.
 *
 * Semantik dikunci Interfaces Task 1: aktor withinScope strict
 * terhadap proyek (AuthorizationException); proyek tidak Closed
 * (PROJECT_CLOSED lewat AssertsProjectNotClosed, sebelum tulis);
 * `title` wajib non-kosong sesudah trim (ValidationException
 * field `title`); `rab_item_id` bila terisi wajib RabItem tanpa
 * trashed milik proyek yang sama (DomainException
 * QUALITY_PLAN_RAB_ITEM_NOT_USABLE). Penugasan baru anti-arsip:
 * RabItem terarsip tidak dapat dipilih untuk rencana baru.
 *
 * Pembuatan/perubahan menghasilkan tepat satu audit generik
 * observer per perubahan (tanpa audit manual, tanpa suppress):
 * service berjalan dalam CompanyContext proyek sehingga audit
 * ter-scope company/branch proyek beraktor pembuat/pengubah.
 */
class QualityPlanService
{
    use AssertsProjectNotClosed, ChecksCompanyBranch;

    public function __construct(
        private readonly CompanyContext $companyContext,
    ) {}

    /**
     * Buat rencana mutu untuk satu proyek (RabItem opsional).
     *
     * @param  array<string, mixed>  $data  project_id, title, rab_item_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek
     * @throws DomainException PROJECT_CLOSED | QUALITY_PLAN_RAB_ITEM_NOT_USABLE
     * @throws ModelNotFoundException Bila proyek tidak ada/terarsip
     * @throws ValidationException Bila title kosong sesudah trim (field title)
     */
    public function create(array $data, User $actor): QualityPlan
    {
        $project = $this->findProjectForWrite($data['project_id'] ?? null);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        $title = $this->requireTitle($data['title'] ?? null);
        $rabItemId = array_key_exists('rab_item_id', $data)
            ? $this->resolveRabItemId($data['rab_item_id'], $project)
            : null;

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            (int) $actor->getAuthIdentifier(),
            fn (): QualityPlan => QualityPlan::create([
                'company_id' => (int) $project->company_id,
                'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
                'project_id' => (int) $project->id,
                'rab_item_id' => $rabItemId,
                'title' => $title,
                'notes' => $this->normalizeNullableText($data['notes'] ?? null),
            ]),
        );
    }

    /**
     * Ubah rencana mutu. Kunci yang absen mempertahankan nilai
     * tersimpan; `rab_item_id` null eksplisit mengosongkan
     * penautan item. Proyek pemilik tidak dapat berpindah lewat
     * update (tidak ada kunci project_id yang dibaca di sini).
     *
     * @param  array<string, mixed>  $data  title?, rab_item_id?, notes?
     *
     * @throws AuthorizationException Bila aktor di luar scope strict proyek pemilik
     * @throws DomainException PROJECT_CLOSED | QUALITY_PLAN_RAB_ITEM_NOT_USABLE
     * @throws ModelNotFoundException Bila rencana/proyek tidak ada/terarsip
     * @throws ValidationException Bila title terisi tetapi kosong sesudah trim (field title)
     */
    public function update(int $qualityPlanId, array $data, User $actor): QualityPlan
    {
        $plan = $this->findQualityPlan($qualityPlanId);
        $project = $this->findProject((int) $plan->project_id);
        $this->assertWithinStrictScope($actor, $project);
        $this->assertProjectNotClosed($project);

        if (array_key_exists('title', $data)) {
            $plan->title = $this->requireTitle($data['title']);
        }

        if (array_key_exists('rab_item_id', $data)) {
            $plan->rab_item_id = $this->resolveRabItemId($data['rab_item_id'], $project);
        }

        if (array_key_exists('notes', $data)) {
            $plan->notes = $this->normalizeNullableText($data['notes']);
        }

        $actorId = (int) $actor->getAuthIdentifier();

        return $this->companyContext->runWith(
            (int) $project->company_id,
            $project->branch_id !== null ? (int) $project->branch_id : null,
            $actorId,
            function () use ($plan): QualityPlan {
                $plan->save();

                return $plan;
            },
        );
    }

    /**
     * @throws ValidationException field title
     */
    private function requireTitle(mixed $value): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            throw ValidationException::withMessages([
                'title' => ['Judul rencana mutu wajib diisi.'],
            ]);
        }

        $title = trim((string) $value);

        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['Judul rencana mutu wajib diisi.'],
            ]);
        }

        return $title;
    }

    /**
     * RabItem rujukan opsional: kosong menjadi null; bila terisi
     * wajib ditemukan tanpa trashed dan milik proyek yang sama.
     *
     * @throws DomainException QUALITY_PLAN_RAB_ITEM_NOT_USABLE
     */
    private function resolveRabItemId(mixed $value, Project $project): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $itemId = $this->positiveId($value);

        $item = $itemId !== null
            ? RabItem::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->find($itemId)
            : null;

        if ($item === null || (int) $item->project_id !== (int) $project->id) {
            throw new DomainException('QUALITY_PLAN_RAB_ITEM_NOT_USABLE');
        }

        return (int) $item->id;
    }

    private function findQualityPlan(int $qualityPlanId): QualityPlan
    {
        return QualityPlan::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($qualityPlanId);
    }

    private function findProjectForWrite(mixed $value): Project
    {
        $projectId = $this->positiveId($value);

        if ($projectId === null) {
            throw ValidationException::withMessages([
                'project_id' => ['Proyek wajib dipilih.'],
            ]);
        }

        return $this->findProject($projectId);
    }

    private function findProject(int $projectId): Project
    {
        // Lookup tanpa global scope konteks ambient; whereNull
        // menolak proyek terarsip (ModelNotFound).
        return Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->findOrFail($projectId);
    }

    private function assertWithinStrictScope(User $actor, Model $record): void
    {
        if (! $this->withinScope($actor, $record)) {
            throw new AuthorizationException('Aktor berada di luar scope company/branch proyek pada rencana mutu.');
        }
    }

    /**
     * Id positif dari nilai mixed (int, float integral, atau
     * string numerik polos); selain itu null.
     */
    private function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value
            && $value > 0 && $value <= (float) PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $id = (int) trim($value);

            return $id > 0 ? $id : null;
        }

        return null;
    }

    private function normalizeNullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

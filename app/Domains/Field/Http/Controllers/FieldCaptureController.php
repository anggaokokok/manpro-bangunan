<?php

namespace App\Domains\Field\Http\Controllers;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Policies\Concerns\ChecksCompanyBranch;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Halaman tangkap lapangan offline (Task 7 Tahap 5): Blade
 * mandiri di luar panel Filament (bukan panel kedua), route
 * GET /field/capture dalam grup web existing dengan auth
 * Filament (ruling K5). Controller pertama domain ini —
 * mengikuti pola query tanpa global scope + trait scope
 * existing (ruling K16), bukan pola controller yang tak ada.
 *
 * Opsi server-rendered: proyek terbaca aktor (withinReadScope
 * lenient, proyek Closed dikecualikan), per proyek RabItem dari
 * revisi Approved saja, serta master aktif se-company yang
 * kompatibel scope proyek (company sama dengan proyek;
 * branch_id null atau sama dengan branch proyek, dan untuk
 * proyek branch-null hanya master branch-null — aturan
 * usable yang sama dengan DailyReportService). Identitas
 * pemilik sesi (user id + company id) dicap ke setiap item
 * antrean IndexedDB oleh halaman (ruling K6 owner-guard) dan
 * nama login ditampilkan sebagai measured_by default —
 * nilai yang dikirim ke endpoint Task 6 adalah id aktor
 * (kolom measured_by adalah FK int; kosong berarti aktor).
 */
class FieldCaptureController extends Controller
{
    use ChecksCompanyBranch;

    public function index(Request $request): View
    {
        /** @var User $actor */
        $actor = $request->user();

        $projects = Project::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->get()
            ->filter(fn (Project $project): bool => $project->status !== Project::STATUS_CLOSED
                && $this->withinReadScope($actor, $project))
            ->values();

        $projectsData = $projects->map(fn (Project $project): array => [
            'id' => (int) $project->id,
            'code' => (string) $project->code,
            'name' => (string) $project->name,
            'rab_items' => $this->rabItemsFor($project),
            'workers' => $this->activeMastersFor($project, Worker::class),
            'subcontractors' => $this->activeMastersFor($project, Subcontractor::class),
            'equipment' => $this->activeMastersFor($project, Equipment::class),
        ])->all();

        return view('field.capture', [
            'projectsData' => $projectsData,
            'actorName' => (string) $actor->name,
            'actorId' => (int) $actor->getAuthIdentifier(),
            'actorCompanyId' => $actor->getAttribute('company_id') !== null
                ? (int) $actor->getAttribute('company_id')
                : null,
        ]);
    }

    /**
     * RabItem proyek dari revisi Approved saja (tanpa global
     * scope, tanpa baris terarsip).
     *
     * @return list<array{id: int, code: string, name: string}>
     */
    private function rabItemsFor(Project $project): array
    {
        $approvedRevisionIds = RabRevision::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $project->id)
            ->where('status', RabRevision::STATUS_APPROVED)
            ->pluck('id');

        return RabItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('project_id', $project->id)
            ->whereIn('rab_revision_id', $approvedRevisionIds)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (RabItem $item): array => [
                'id' => (int) $item->id,
                'code' => (string) $item->code,
                'name' => (string) $item->name,
            ])
            ->all();
    }

    /**
     * Master aktif (Worker/Subcontractor/Equipment) yang
     * kompatibel scope proyek dengan aturan usable kanonis:
     * se-company dengan proyek, dan branch_id entitas null
     * atau sama dengan branch proyek — untuk proyek
     * branch-null berarti hanya master branch-null.
     *
     * @param  class-string<Worker|Subcontractor|Equipment>  $modelClass
     * @return list<array{id: int, code: string, name: string}>
     */
    private function activeMastersFor(Project $project, string $modelClass): array
    {
        $query = $modelClass::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where('company_id', $project->getAttribute('company_id'))
            ->orderBy('name');

        if ($project->getAttribute('branch_id') !== null) {
            $query->where(function ($constraint) use ($project): void {
                $constraint->whereNull('branch_id')
                    ->orWhere('branch_id', $project->getAttribute('branch_id'));
            });
        } else {
            $query->whereNull('branch_id');
        }

        return $query->get(['id', 'code', 'name'])
            ->map(fn ($master): array => [
                'id' => (int) $master->id,
                'code' => (string) $master->code,
                'name' => (string) $master->name,
            ])
            ->all();
    }
}

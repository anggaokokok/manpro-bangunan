<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProgressEntryLockOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_update_draft_still_changes_item_and_volume(): void
    {
        // Entry Draft dipindah ke RabItem lain se-revisi + volume
        // baru lewat updateDraft dengan urutan kunci baru: sukses,
        // snapshot tidak berubah (tetap Draft), kumulatif Approved
        // tidak bergerak.
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);

        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        $itemAwal = $this->rabItemInRevision($company, $branch, $project, $revision, '100.0000');
        $itemBaru = $this->rabItemInRevision($company, $branch, $project, $revision, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        // Approved 60 pada item baru menjadi jangkar kumulatif:
        // perpindahan entry Draft tidak boleh menggerakkannya.
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $itemBaru->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_APPROVED, 'period_volume' => '60.0000',
            'progress_date' => '2026-03-05',
        ]);

        $entry = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $itemAwal->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
        ], $actor);

        $updated = $service->updateDraft($entry->id, [
            'daily_report_id' => $report->id,
            'rab_item_id' => $itemBaru->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '25.0000',
        ], $actor);

        $this->assertSame((int) $itemBaru->id, (int) $updated->rab_item_id);
        $this->assertSame('25.0000', $updated->period_volume);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $updated->status);
        $this->assertNull($updated->cumulative_volume);
        $this->assertSame('60.0000', $service->cumulativeApprovedVolume($itemBaru->id));
        $this->assertSame('0.0000', $service->cumulativeApprovedVolume($itemAwal->id));
    }

    public function test_update_draft_locks_entry_before_rab_items(): void
    {
        // Pin struktural urutan kanonis updateDraft: entry ->
        // RabItem (lama dari entry terkunci + baru hasil resolusi,
        // terurut id naik) -> laporan. Posisi relatif panggilan
        // kunci dibaca dari sumber service (terbukti di sqlite
        // tanpa klaim race dua-koneksi).
        $source = file_get_contents(base_path('app/Domains/Field/Services/ProgressEntryService.php'));
        $this->assertIsString($source);

        $from = strpos($source, 'public function updateDraft(');
        $this->assertNotFalse($from);
        $to = strpos($source, 'public function cumulativeApprovedVolume(', $from);
        $this->assertNotFalse($to);
        $segment = substr($source, $from, $to - $from);

        $lockEntryPos = strpos($segment, '$this->lockProgressEntry(');
        $lockItemPos = strpos($segment, '$this->lockRabItem(');
        $lockReportPos = strpos($segment, '$this->lockDailyReport(');

        $this->assertNotFalse($lockEntryPos, 'updateDraft wajib mengunci entry via lockProgressEntry.');
        $this->assertNotFalse($lockItemPos, 'updateDraft wajib mengunci RabItem via lockRabItem.');
        $this->assertNotFalse($lockReportPos, 'updateDraft wajib mengunci laporan via lockDailyReport.');
        $this->assertLessThan($lockItemPos, $lockEntryPos, 'Entry wajib terkunci sebelum RabItem.');
        $this->assertLessThan($lockReportPos, $lockItemPos, 'RabItem wajib terkunci sebelum laporan.');

        // Item lama ikut dikunci dari instance entry terkunci (bukan
        // snapshot pra-transaksi), digabung item baru terurut id.
        $this->assertStringContainsString('(int) $lockedEntry->rab_item_id', $segment);
        $this->assertStringContainsString('sort($itemIdsToLock, SORT_NUMERIC)', $segment);
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $actor = User::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
        ]);

        return [$company, $branch, $project, $actor];
    }

    private function rabItemInRevision(Company $company, Branch $branch, Project $project, RabRevision $revision, string $volume): RabItem
    {
        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => $volume,
        ]);
    }

    private function draftReport(Company $company, Branch $branch, Project $project, User $actor, string $date): DailyReport
    {
        return app(DailyReportService::class)->create([
            'project_id' => $project->id,
            'report_date' => $date,
        ], $actor);
    }
}

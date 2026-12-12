<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Filament\Resources\Pages\CreateProgressEntry;
use App\Domains\Field\Filament\Resources\Pages\EditProgressEntry;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ProgressEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_entry_on_approved_revision_and_physical_percent(): void
    {
        // Proyek + RabRevision Approved dengan satu RabItem volume '100.0000',
        // DailyReport Draft proyek yang sama, aktor se-scope.
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        $entry = app(ProgressEntryService::class)->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '37.5000',
        ], $actor);

        $this->assertSame('Draft', $entry->status);
        $this->assertSame($actor->id, $entry->measured_by);
        // % fisik hanya dari Approved: entry Draft belum dihitung.
        $this->assertSame('0.0000', app(ProgressEntryService::class)->physicalPercent($item->id));
        $this->assertSame('0.0000', app(ProgressEntryService::class)->cumulativeApprovedVolume($item->id));

        // Snapshot kumulatif diisi Task 5 saat Approved; di Task 2 selalu null.
        $this->assertNull($entry->cumulative_volume);
        $this->assertSame('37.5000', $entry->period_volume);
        $this->assertSame('2026-03-05', $entry->progress_date->format('Y-m-d'));
        $this->assertSame((int) $project->id, (int) $entry->project_id);

        // Satu audit generik observer untuk pembuatan entry (tanpa audit manual).
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', ProgressEntry::class)
            ->where('auditable_id', $entry->id)
            ->where('event', 'created')
            ->count());
    }

    public function test_cumulative_reserved_volume_cannot_exceed_rab_item_volume(): void
    {
        // Resolusi K3 (ruling preflight mengalahkan komentar test brief):
        // reservasi = Draft + Submitted + Approved (Rejected tidak
        // dihitung); pembuatan yang melampaui volume RabItem ditolak
        // di create. Item volume 100. Entry Approved 60 (factory
        // langsung berstatus Approved) + kandidat Draft 50 ->
        // PROGRESS_VOLUME_EXCEEDED. Kandidat tepat 40 berhasil.
        // Sesudahnya kandidat 0.0001 lagi -> PROGRESS_VOLUME_EXCEEDED
        // karena Draft 40 kini ikut menahan volume (definisi K3).
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        $this->recordEntry($company, $branch, $project, $actor, $report, $item, '60.0000', ProgressEntry::STATUS_APPROVED);

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '50.0000',
            ], $actor);
            $this->fail('Kandidat 50 di atas Approved 60 pada volume 100 harus PROGRESS_VOLUME_EXCEEDED.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_VOLUME_EXCEEDED', $e->getMessage());
        }
        $this->assertSame(1, ProgressEntry::query()->count());

        // Kandidat tepat 40 berhasil (60 + 40 = 100).
        $draftForty = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '40.0000',
        ], $actor);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $draftForty->status);

        // 0.0001 berikutnya ditolak: Draft 40 menahan volume per K3.
        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '0.0001',
            ], $actor);
            $this->fail('Kandidat 0.0001 sesudah Draft tepat 40 harus PROGRESS_VOLUME_EXCEEDED per K3.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_VOLUME_EXCEEDED', $e->getMessage());
        }
        $this->assertSame(2, ProgressEntry::query()->count());

        // Kumulatif/% fisik tetap murni Approved (Draft penahan tidak dihitung).
        $this->assertSame('60.0000', $service->cumulativeApprovedVolume($item->id));
        $this->assertSame('60.0000', $service->physicalPercent($item->id));

        // Entry Rejected tidak ikut menahan volume: item lain volume
        // 100 dengan Approved 60 + Rejected 40 tetap menerima Draft 40.
        $otherItem = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $this->recordEntry($company, $branch, $project, $actor, $report, $otherItem, '60.0000', ProgressEntry::STATUS_APPROVED);
        $this->recordEntry($company, $branch, $project, $actor, $report, $otherItem, '40.0000', 'Rejected');

        $accepted = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $otherItem->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '40.0000',
        ], $actor);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $accepted->status);
    }

    public function test_entry_requires_approved_revision(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $approvedItem = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $entry = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $approvedItem->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
        ], $actor);

        foreach ([RabRevision::STATUS_DRAFT, RabRevision::STATUS_SUBMITTED, RabRevision::STATUS_REJECTED, RabRevision::STATUS_SUPERSEDED] as $status) {
            $item = $this->rabItem($company, $branch, $project, $status, '100.0000');

            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => '10.0000',
                ], $actor);
                $this->fail("Create pada revisi {$status} harus RAB_REVISION_NOT_APPROVED.");
            } catch (DomainException $e) {
                $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
            }

            try {
                $service->updateDraft($entry->id, [
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => '10.0000',
                ], $actor);
                $this->fail("updateDraft ke item revisi {$status} harus RAB_REVISION_NOT_APPROVED.");
            } catch (DomainException $e) {
                $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
            }
        }

        // Revisi induk terarsip juga ditolak dengan kode yang sama.
        $trashedRevisionItem = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $trashedRevisionItem->rabRevision()->sole()->delete();

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $trashedRevisionItem->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Create pada item dari revisi terarsip harus RAB_REVISION_NOT_APPROVED.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_NOT_APPROVED', $e->getMessage());
        }

        $this->assertSame(1, ProgressEntry::query()->count());
        $this->assertSame((int) $approvedItem->id, (int) $entry->fresh()->rab_item_id);
    }

    public function test_entry_rejects_cross_project_item_and_non_draft_report(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        // Item milik proyek lain -> mismatch terhadap proyek laporan.
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002']);
        $foreignItem = $this->rabItem($company, $branch, $otherProject, RabRevision::STATUS_APPROVED, '100.0000');

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $foreignItem->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Item lintas proyek harus PROGRESS_RAB_ITEM_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_RAB_ITEM_MISMATCH', $e->getMessage());
        }

        // Item terarsip -> mismatch yang sama.
        $trashedItem = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $trashedItem->delete();

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $trashedItem->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Item terarsip harus PROGRESS_RAB_ITEM_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_RAB_ITEM_MISMATCH', $e->getMessage());
        }

        // Item tidak ditemukan -> mismatch yang sama.
        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => 999999,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Item tidak ada harus PROGRESS_RAB_ITEM_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_RAB_ITEM_MISMATCH', $e->getMessage());
        }

        // Laporan tidak ada -> PROGRESS_REPORT_NOT_DRAFT.
        try {
            $service->create([
                'daily_report_id' => 999999,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Laporan tidak ada harus PROGRESS_REPORT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_REPORT_NOT_DRAFT', $e->getMessage());
        }

        // Laporan Submitted -> PROGRESS_REPORT_NOT_DRAFT.
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        app(DailyReportService::class)->submit($report->id, $actor);

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Entry pada laporan Submitted harus PROGRESS_REPORT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_REPORT_NOT_DRAFT', $e->getMessage());
        }

        $this->assertSame(0, ProgressEntry::query()->count());
    }

    public function test_period_volume_must_be_strict_decimal(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        // Eksponen, negatif, nol, dan >4 digit desimal ditolak pada
        // field period_volume (tidak dibulatkan diam-diam oleh bcmath).
        foreach (['1e3', '-5', '0', '1.23456'] as $invalidVolume) {
            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => $invalidVolume,
                ], $actor);
                $this->fail("period_volume {$invalidVolume} harus ValidationException field period_volume.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('period_volume', $e->errors());
            }
        }

        // Float dengan >4 digit desimal juga ditolak pada field
        // yang sama: jalur float memformat 10 digit sebelum
        // regex yang sama, sehingga 1.23456 tidak dibulatkan
        // diam-diam menjadi '1.2346' dan 0.00005 tidak menjadi
        // '0.0001' (fix round 1 review Task 2).
        foreach ([1.23456, 0.00005] as $invalidFloat) {
            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => $invalidFloat,
                ], $actor);
                $this->fail("period_volume float {$invalidFloat} harus ValidationException field period_volume.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('period_volume', $e->errors());
            }
        }

        $this->assertSame(0, ProgressEntry::query()->count());

        // Nilai valid tanpa skala penuh dinormalisasi ke skala 4.
        $entry = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '5',
        ], $actor);
        $this->assertSame('5.0000', $entry->period_volume);

        // Float valid tetap ternormalisasi ke skala 4 persis
        // seperti sebelumnya (1.5, 2.0, 0.1).
        foreach ([[1.5, '1.5000'], [2.0, '2.0000'], [0.1, '0.1000']] as [$validFloat, $expected]) {
            $floatEntry = $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => $validFloat,
            ], $actor);
            $this->assertSame($expected, $floatEntry->period_volume);
        }
    }

    public function test_progress_date_must_be_strict_ymd(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        foreach (['05/03/2026', '2026-02-30'] as $invalidDate) {
            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => $invalidDate,
                    'period_volume' => '10.0000',
                ], $actor);
                $this->fail("progress_date {$invalidDate} harus ValidationException field progress_date.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('progress_date', $e->errors());
            }
        }

        $this->assertSame(0, ProgressEntry::query()->count());
    }

    public function test_update_draft_only_for_draft_entry_on_draft_report(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $otherItem = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $otherReport = $this->draftReport($company, $branch, $project, $actor, '2026-03-06');

        $entry = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
            'notes' => 'Awal',
        ], $actor);

        // Update sukses: volume/tanggal/catatan berubah, tetap Draft.
        $updated = $service->updateDraft($entry->id, [
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-04',
            'period_volume' => '12.5000',
            'notes' => 'Koreksi',
        ], $actor);
        $this->assertSame('Draft', $updated->status);
        $this->assertSame('12.5000', $updated->period_volume);
        $this->assertSame('2026-03-04', $updated->progress_date->format('Y-m-d'));
        $this->assertSame('Koreksi', $updated->notes);

        // Berpindah laporan + item selama validasi pasangan baru lolos.
        $moved = $service->updateDraft($entry->id, [
            'daily_report_id' => $otherReport->id,
            'rab_item_id' => $otherItem->id,
            'progress_date' => '2026-03-06',
            'period_volume' => '12.5000',
        ], $actor);
        $this->assertSame((int) $otherReport->id, (int) $moved->daily_report_id);
        $this->assertSame((int) $otherItem->id, (int) $moved->rab_item_id);

        // Entry non-Draft tidak dapat diubah. (Fixture Submitted
        // sengaja pada $otherItem agar tidak mengotori aritmetika
        // reservasi $item di bawah.)
        $submittedEntry = $this->recordEntry($company, $branch, $project, $actor, $report, $otherItem, '5.0000', ProgressEntry::STATUS_SUBMITTED);

        try {
            $service->updateDraft($submittedEntry->id, [
                'daily_report_id' => $report->id,
                'rab_item_id' => $otherItem->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '6.0000',
            ], $actor);
            $this->fail('updateDraft pada entry Submitted harus PROGRESS_ENTRY_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_ENTRY_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame('5.0000', $submittedEntry->fresh()->period_volume);

        // Entry Draft di bawah laporan yang sudah Submitted beku.
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
        app(DailyReportService::class)->submit($otherReport->id, $actor);

        try {
            $service->updateDraft($entry->id, [
                'daily_report_id' => $otherReport->id,
                'rab_item_id' => $otherItem->id,
                'progress_date' => '2026-03-06',
                'period_volume' => '1.0000',
            ], $actor);
            $this->fail('updateDraft pada laporan Submitted harus PROGRESS_REPORT_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_REPORT_NOT_DRAFT', $e->getMessage());
        }
        $this->assertSame('12.5000', $entry->fresh()->period_volume);

        // Pemeriksaan reservasi update mengecualikan entry itu sendiri.
        $thirdReport = $this->draftReport($company, $branch, $project, $actor, '2026-03-07');
        $big = $service->create([
            'daily_report_id' => $thirdReport->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-07',
            'period_volume' => '80.0000',
        ], $actor);
        $small = $service->create([
            'daily_report_id' => $thirdReport->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-07',
            'period_volume' => '10.0000',
        ], $actor);

        try {
            $service->updateDraft($small->id, [
                'daily_report_id' => $thirdReport->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-07',
                'period_volume' => '30.0000',
            ], $actor);
            $this->fail('updateDraft yang melampaui volume (80 + 30 > 100) harus PROGRESS_VOLUME_EXCEEDED.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_VOLUME_EXCEEDED', $e->getMessage());
        }
        $this->assertSame('10.0000', $small->fresh()->period_volume);

        // 80 + 20 = 100 lolos tepat karena entry sendiri dikecualikan.
        $service->updateDraft($small->id, [
            'daily_report_id' => $thirdReport->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-07',
            'period_volume' => '20.0000',
        ], $actor);
        $this->assertSame('20.0000', $small->fresh()->period_volume);
        $this->assertSame('80.0000', $big->fresh()->period_volume);
    }

    public function test_closed_project_and_out_of_scope_actor_are_rejected(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);

        // Proyek Closed menolak pembuatan entry baru.
        $closedProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED]);
        $closedItem = $this->rabItem($company, $branch, $closedProject, RabRevision::STATUS_APPROVED, '100.0000');
        $closedReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $closedProject->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-05', 'status' => DailyReport::STATUS_DRAFT,
        ]);

        try {
            $service->create([
                'daily_report_id' => $closedReport->id,
                'rab_item_id' => $closedItem->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
            ], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        // Aktor di luar scope strict (cabang lain / company lain) ditolak.
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $branch->id]);

        foreach ([$otherBranchActor, $foreignActor] as $outsideActor) {
            $this->useCompanyContext($outsideActor);

            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => '10.0000',
                ], $outsideActor);
                $this->fail('Aktor di luar scope harus AuthorizationException.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, ProgressEntry::query()->count());
    }

    public function test_measured_by_and_client_uuid_are_validated(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $measurer = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignUser = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $branch->id]);

        // measured_by terpilih se-company tersimpan apa adanya.
        $entry = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
            'measured_by' => $measurer->id,
        ], $actor);
        $this->assertSame((int) $measurer->id, (int) $entry->measured_by);

        // measured_by lintas-company / tidak ada -> ValidationException.
        foreach ([$foreignUser->id, 999999] as $invalidMeasurer) {
            try {
                $service->create([
                    'daily_report_id' => $report->id,
                    'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05',
                    'period_volume' => '10.0000',
                    'measured_by' => $invalidMeasurer,
                ], $actor);
                $this->fail('measured_by di luar company proyek harus ValidationException field measured_by.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('measured_by', $e->errors());
            }
        }

        // client_uuid: format UUID wajib dan belum terpakai entry lain.
        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
                'client_uuid' => 'bukan-uuid',
            ], $actor);
            $this->fail('client_uuid tidak berformat UUID harus ValidationException field client_uuid.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('client_uuid', $e->errors());
        }

        $uuid = '123e4567-e89b-42d3-a456-426614174001';
        $withUuid = $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
            'client_uuid' => $uuid,
        ], $actor);
        $this->assertSame($uuid, $withUuid->client_uuid);

        try {
            $service->create([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '10.0000',
                'client_uuid' => $uuid,
            ], $actor);
            $this->fail('client_uuid yang sudah terpakai harus ValidationException field client_uuid.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('client_uuid', $e->errors());
        }
    }

    public function test_physical_percent_uses_approved_only_with_bcmath_precision(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEntryService::class);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '3.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');

        $this->recordEntry($company, $branch, $project, $actor, $report, $item, '1.0000', ProgressEntry::STATUS_APPROVED);
        $this->recordEntry($company, $branch, $project, $actor, $report, $item, '0.5000', ProgressEntry::STATUS_SUBMITTED);
        $service->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '1.0000',
        ], $actor);

        // Hanya Approved yang masuk kumulatif/%: 1/3 x 100 skala 4.
        $this->assertSame('1.0000', $service->cumulativeApprovedVolume($item->id));
        $this->assertSame('33.3333', $service->physicalPercent($item->id));

        // Item tidak ditemukan: kalkulator mengembalikan nol.
        $this->assertSame('0.0000', $service->cumulativeApprovedVolume(999999));
        $this->assertSame('0.0000', $service->physicalPercent(999999));
    }

    public function test_filament_create_progress_entry_persists_draft(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $this->useCompanyContext($actor);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $actor->givePermissionTo(['field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update']);
        $this->actingAs($actor);

        $this->get('/admin/progress-entries/create')->assertOk();

        Livewire::test(CreateProgressEntry::class)
            ->fillForm([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '25.0000',
                'measured_by' => $actor->id,
                'notes' => 'Progres dari form',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('progress_entries', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'status' => 'Draft',
            'measured_by' => $actor->id,
            'period_volume' => '25.0000',
        ]);
        $this->assertNull(ProgressEntry::query()->sole()->cumulative_volume);
    }

    public function test_filament_edit_progress_entry_updates_draft(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project, RabRevision::STATUS_APPROVED, '100.0000');
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $actor->givePermissionTo(['field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update']);
        $this->actingAs($actor);

        $entry = app(ProgressEntryService::class)->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => '10.0000',
        ], $actor);

        Livewire::test(EditProgressEntry::class, ['record' => $entry->id])
            ->fillForm([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-04',
                'period_volume' => '15.5000',
                'notes' => 'Hasil edit form',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $entry->fresh();
        $this->assertSame('15.5000', $fresh->period_volume);
        $this->assertSame('2026-03-04', $fresh->progress_date->format('Y-m-d'));
        $this->assertSame('Hasil edit form', $fresh->notes);
        $this->assertSame('Draft', $fresh->status);
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001.
     *
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $actor];
    }

    private function rabItem(Company $company, Branch $branch, Project $project, string $revisionStatus, string $volume): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => $revisionStatus,
        ]);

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

    private function recordEntry(Company $company, Branch $branch, Project $project, User $actor, DailyReport $report, RabItem $item, string $volume, string $status): ProgressEntry
    {
        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => $status, 'period_volume' => $volume,
            'progress_date' => '2026-03-05',
        ]);
    }
}

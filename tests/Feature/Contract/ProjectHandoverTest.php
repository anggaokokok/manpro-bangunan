<?php

namespace Tests\Feature\Contract;

use App\Domains\Contract\Filament\Resources\Pages\ListProjects;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Services\ProjectHandoverService;
use App\Domains\Contract\Services\ProjectService;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Services\NonConformanceService;
use App\Domains\Reports\Services\OwnerReportService;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectHandoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_pho_record_requires_signed_minutes_and_blocks_duplicate(): void
    {
        // Urutan brief: recordFho sebelum PHO -> HANDOVER_PHO_REQUIRED (nol
        // baris); recordPho lahir dengan BA signed_minutes Submitted
        // gate-usable + tepat satu audit manual pho_recorded; recordPho
        // kedua -> HANDOVER_ALREADY_RECORDED.
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);

        $this->assertDomainCode(
            fn () => $service->recordFho((int) $project->id, '2026-05-02', $this->file('ba-fho.pdf'), $actor),
            'HANDOVER_PHO_REQUIRED',
        );
        $this->assertSame(0, ProjectHandover::query()->count());
        $this->assertSame(0, DocumentAttachment::query()->count());

        $pho = $service->recordPho((int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $actor, 'BA serah terima sementara');

        $this->assertSame(ProjectHandover::TYPE_PHO, $pho->type);
        $this->assertSame((int) $project->id, (int) $pho->project_id);
        $this->assertSame((int) $company->id, (int) $pho->company_id);
        $this->assertSame((int) $branch->id, (int) $pho->branch_id);
        $this->assertSame('2026-05-01', $pho->handover_date->format('Y-m-d'));
        $this->assertSame('BA serah terima sementara', $pho->notes);
        $this->assertSame((int) $actor->id, (int) $pho->recorded_by);

        $minutes = DocumentAttachment::query()
            ->where('attachable_type', ProjectHandover::class)
            ->where('attachable_id', (int) $pho->id)
            ->where('type', 'signed_minutes')
            ->firstOrFail();
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $minutes->status);
        $this->assertSame((int) $project->id, (int) $minutes->project_id);
        $this->assertSame((int) $actor->id, (int) $minutes->uploaded_by);

        $this->assertTrue($service->hasRecorded((int) $project->id, ProjectHandover::TYPE_PHO));
        $this->assertTrue($service->hasRecorded((int) $project->id, ProjectHandover::TYPE_PHO, new DateTimeImmutable('2026-05-01')));
        $this->assertFalse($service->hasRecorded((int) $project->id, ProjectHandover::TYPE_PHO, new DateTimeImmutable('2026-04-30')));
        $this->assertTrue($service->hasUsableMinutes((int) $project->id, ProjectHandover::TYPE_PHO));

        // Tepat satu audit pada handover: manual pho_recorded, generic
        // created observer ditekan.
        $this->assertSame(1, $this->auditCount(ProjectHandover::class, (int) $pho->id, 'pho_recorded'));
        $this->assertSame(0, $this->auditCount(ProjectHandover::class, (int) $pho->id, 'created'));

        $this->assertDomainCode(
            fn () => $service->recordPho((int) $project->id, '2026-05-03', $this->file('ba-pho-duplikat.pdf'), $actor),
            'HANDOVER_ALREADY_RECORDED',
        );
        $this->assertSame(1, ProjectHandover::query()->count());
        $this->assertSame(1, DocumentAttachment::query()->count());
    }

    public function test_fho_blocked_by_open_ncr_and_date_before_pho(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);
        $service->recordPho((int) $project->id, '2026-05-10', $this->file('ba-pho.pdf'), $actor);

        $this->assertDomainCode(
            fn () => $service->recordFho((int) $project->id, '2026-05-09', $this->file('ba-fho.pdf'), $actor),
            'HANDOVER_DATE_BEFORE_PHO',
        );

        $ncr = $this->openNcr($company, $branch, $project, $actor);
        $this->assertTrue(app(NonConformanceService::class)->hasOpenForProject((int) $project->id));

        $this->assertDomainCode(
            fn () => $service->recordFho((int) $project->id, '2026-05-11', $this->file('ba-fho.pdf'), $actor),
            'HANDOVER_OPEN_NCR',
        );
        $this->assertFalse($service->hasRecorded((int) $project->id, ProjectHandover::TYPE_FHO));

        $ncr->forceFill(['status' => NonConformance::STATUS_CLOSED])->saveQuietly();
        $this->assertFalse(app(NonConformanceService::class)->hasOpenForProject((int) $project->id));

        $fho = $service->recordFho((int) $project->id, '2026-05-11', $this->file('ba-fho.pdf'), $actor);
        $this->assertSame(ProjectHandover::TYPE_FHO, $fho->type);
        $this->assertSame(1, $this->auditCount(ProjectHandover::class, (int) $fho->id, 'fho_recorded'));
        $this->assertSame(0, $this->auditCount(ProjectHandover::class, (int) $fho->id, 'created'));
    }

    public function test_record_handover_rejects_draft_closed_invalid_date_and_out_of_scope_without_writes(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);

        $draft = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-DRAFT',
            'currency_code' => 'IDR', 'status' => Project::STATUS_DRAFT,
        ]);
        $this->assertDomainCode(
            fn () => $service->recordPho((int) $draft->id, '2026-05-01', $this->file('ba.pdf'), $actor),
            'HANDOVER_PROJECT_NOT_ACTIVE',
        );

        $closed = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-CLOSED',
            'currency_code' => 'IDR', 'status' => Project::STATUS_CLOSED,
        ]);
        $this->assertDomainCode(
            fn () => $service->recordPho((int) $closed->id, '2026-05-01', $this->file('ba.pdf'), $actor),
            'PROJECT_CLOSED',
        );

        try {
            $service->recordPho((int) $project->id, '2026-02-30', $this->file('ba.pdf'), $actor);
            $this->fail('Harus melempar ValidationException field handover_date.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('handover_date', $e->errors());
        }

        $otherBranchActor = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY'])->id,
        ]);
        try {
            $service->recordPho((int) $project->id, '2026-05-01', $this->file('ba.pdf'), $otherBranchActor);
            $this->fail('Harus melempar AuthorizationException untuk aktor lintas cabang.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, ProjectHandover::query()->count());
        $this->assertSame(0, DocumentAttachment::query()->count());
    }

    public function test_attach_asbuilt_records_meta_kind_on_project_attachment(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);

        $attachment = $service->attachAsBuilt((int) $project->id, $this->file('as-built.pdf'), '  Gambar akhir proyek  ', $actor);

        $this->assertSame('other', $attachment->type);
        $this->assertSame(Project::class, $attachment->attachable_type);
        $this->assertSame((int) $project->id, (int) $attachment->attachable_id);
        $this->assertSame((int) $project->id, (int) $attachment->project_id);
        $this->assertSame('As-built — Gambar akhir proyek', $attachment->title);
        $this->assertSame(['kind' => 'as_built'], $attachment->meta);

        $draft = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-DRAFT2',
            'currency_code' => 'IDR', 'status' => Project::STATUS_DRAFT,
        ]);
        $this->assertDomainCode(
            fn () => $service->attachAsBuilt((int) $draft->id, $this->file('as-built.pdf'), 'X', $actor),
            'HANDOVER_PROJECT_NOT_ACTIVE',
        );
        $this->assertSame(1, DocumentAttachment::query()->count());
    }

    public function test_final_close_requires_fho_asbuilt_zero_retention_and_zero_ncr_then_project_closed_read_only(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);

        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => '100000000.00', 'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
                ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
            ],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');

        // Gerbang satu per satu pada fixture yang sama, urutan brief:
        // FHO -> NCR -> as-built -> retensi.
        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_FHO_REQUIRED');

        $service->recordPho((int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $actor);
        $service->recordFho((int) $project->id, '2026-05-02', $this->file('ba-fho.pdf'), $actor);

        $ncr = $this->openNcr($company, $branch, $project, $actor);
        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_OPEN_NCR');

        $ncr->forceFill(['status' => NonConformance::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_AS_BUILT_REQUIRED');

        $service->attachAsBuilt((int) $project->id, $this->file('as-built.pdf'), 'Gambar akhir', $actor);

        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_RETENTION_OUTSTANDING');
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        app(FinancialTransactionService::class)->releaseRetention([
            'project_id' => (int) $project->id, 'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '500000.00', 'retention_stage' => 'FHO',
        ], $actor);

        $closedProject = $service->finalClose((int) $project->id, $actor);
        $this->assertSame(Project::STATUS_CLOSED, $closedProject->status);
        $this->assertSame(Project::STATUS_CLOSED, $project->fresh()->status);

        // Closed menolak tulisan kas baru dan pencatatan handover baru.
        $this->assertDomainCode(fn () => app(FinancialTransactionService::class)->createManual([
            'project_id' => (int) $project->id, 'transaction_date' => '2026-05-11',
            'category' => 'direct_cost', 'amount' => '1000.00',
        ], $actor), 'PROJECT_CLOSED');
        $this->assertSame(1, FinancialTransaction::query()->where('category', 'retention_release')->count());

        $this->assertDomainCode(
            fn () => $service->recordPho((int) $project->id, '2026-05-12', $this->file('ba.pdf'), $actor),
            'PROJECT_CLOSED',
        );
        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'PROJECT_CLOSED');

        // Baca tetap bisa sesudah Closed (laporan owner read-only).
        $report = app(OwnerReportService::class)->forProject(
            (int) $project->id,
            $actor,
            new DateTimeImmutable('2026-05-10'),
        );
        $this->assertSame((int) $project->id, $report['project_id']);
        $this->assertSame('500000.00', $report['retention_released_amount']);
        $this->assertSame('0.00', $report['retention_outstanding_amount']);
    }

    public function test_final_close_requires_usable_fho_minutes_and_active_project(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(ProjectHandoverService::class);

        $draft = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-DRAFT3',
            'currency_code' => 'IDR', 'status' => Project::STATUS_DRAFT,
        ]);
        ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $draft->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $actor->id,
        ]);
        $this->assertDomainCode(fn () => $service->finalClose((int) $draft->id, $actor), 'HANDOVER_PROJECT_NOT_ACTIVE');

        $fho = ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $actor->id,
        ]);

        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_MINUTES_REQUIRED');

        $minutes = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'attachable_type' => ProjectHandover::class, 'attachable_id' => $fho->id,
            'type' => 'signed_minutes', 'status' => DocumentAttachment::STATUS_DRAFT,
            'uploaded_by' => $actor->id,
        ]);
        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_MINUTES_REQUIRED');

        $minutes->forceFill([
            'status' => DocumentAttachment::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ])->saveQuietly();

        // BA usable kini ada; gerbang berikutnya (as-built) yang menolak.
        $this->assertDomainCode(fn () => $service->finalClose((int) $project->id, $actor), 'HANDOVER_AS_BUILT_REQUIRED');
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);
    }

    public function test_generic_close_active_without_fho_or_usable_minutes_rejected_and_draft_close_allowed(): void
    {
        // Ruling Task 8: transisi Active->Closed hanya lewat prasyarat
        // final; aksi generik close (ProjectService::close) untuk
        // proyek Active wajib menolak tanpa FHO / tanpa BA usable,
        // dan update status Active->Closed tidak menjadi bypass.
        // Draft->Closed tetap sederhana.
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $projects = app(ProjectService::class);

        $this->assertDomainCode(
            fn () => $projects->close((int) $project->id, $actor),
            'HANDOVER_FHO_REQUIRED',
        );
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        $this->assertDomainCode(
            fn () => $projects->update((int) $project->id, ['status' => Project::STATUS_CLOSED], $actor),
            'HANDOVER_FHO_REQUIRED',
        );
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        // FHO tercatat tetapi berita acaranya belum gate-usable.
        $withFhoOnly = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-FHOONLY',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $withFhoOnly->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $actor->id,
        ]);
        $this->assertDomainCode(
            fn () => $projects->close((int) $withFhoOnly->id, $actor),
            'HANDOVER_MINUTES_REQUIRED',
        );
        $this->assertSame(Project::STATUS_ACTIVE, $withFhoOnly->fresh()->status);

        $draft = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-DRAFTCL',
            'currency_code' => 'IDR', 'status' => Project::STATUS_DRAFT,
        ]);
        $closed = $projects->close((int) $draft->id, $actor);
        $this->assertSame(Project::STATUS_CLOSED, $closed->status);
        $this->assertSame(Project::STATUS_CLOSED, $draft->fresh()->status);
    }

    public function test_generic_close_active_with_fho_blocked_by_open_ncr_missing_asbuilt_and_retention_then_succeeds(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $handover = app(ProjectHandoverService::class);
        $projects = app(ProjectService::class);

        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => '100000000.00', 'currency_code' => 'IDR', 'retention_percent' => '5.00',
            'retention_release_schedule' => [
                ['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []],
                ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []],
            ],
        ]);
        $this->invoice($company, $branch, $project, $contract, '500000.00');

        $handover->recordPho((int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $actor);
        $handover->recordFho((int) $project->id, '2026-05-02', $this->file('ba-fho.pdf'), $actor);

        $this->assertDomainCode(
            fn () => $projects->close((int) $project->id, $actor),
            'HANDOVER_AS_BUILT_REQUIRED',
        );

        $ncr = $this->openNcr($company, $branch, $project, $actor);
        $this->assertDomainCode(
            fn () => $projects->close((int) $project->id, $actor),
            'HANDOVER_OPEN_NCR',
        );
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        $ncr->forceFill(['status' => NonConformance::STATUS_CLOSED])->saveQuietly();
        $handover->attachAsBuilt((int) $project->id, $this->file('as-built.pdf'), 'Gambar akhir', $actor);

        $this->assertDomainCode(
            fn () => $projects->close((int) $project->id, $actor),
            'HANDOVER_RETENTION_OUTSTANDING',
        );
        $this->assertSame(Project::STATUS_ACTIVE, $project->fresh()->status);

        app(FinancialTransactionService::class)->releaseRetention([
            'project_id' => (int) $project->id, 'contract_id' => (int) $contract->id,
            'transaction_date' => '2026-05-10', 'amount' => '500000.00', 'retention_stage' => 'FHO',
        ], $actor);

        // Seluruh prasyarat terpenuhi: close generik kini lolos (jalur
        // yang sama dengan finalClose sesudah gerbangnya).
        $closed = $projects->close((int) $project->id, $actor);
        $this->assertSame(Project::STATUS_CLOSED, $closed->status);
    }

    public function test_tutup_final_action_hidden_without_fho_and_generic_close_gating(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $actor->givePermissionTo([
            'contract.projects.view', 'contract.projects.update', 'contract.projects.close',
        ]);
        $this->actingAs($actor);

        $withFho = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-FHO',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        ProjectHandover::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $withFho->id,
            'type' => ProjectHandover::TYPE_FHO, 'handover_date' => '2026-05-02', 'recorded_by' => $actor->id,
        ]);
        $draft = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ-DRAFT4',
            'currency_code' => 'IDR', 'status' => Project::STATUS_DRAFT,
        ]);

        Livewire::test(ListProjects::class)
            ->assertTableActionHidden('tutup_final', $project)
            ->assertTableActionVisible('tutup_final', $withFho)
            ->assertTableActionHidden('close', $project)
            ->assertTableActionVisible('close', $withFho)
            ->assertTableActionVisible('close', $draft);
    }

    public function test_record_pho_attach_failure_rolls_back_handover_and_allows_retry(): void
    {
        // Ruling P-2: record+attach+submit satu transaksi dengan kunci
        // proyek pertama. Attach yang gagal (branch proyek milik
        // company lain -> penomoran menolak) tidak meninggalkan baris
        // handover yatim yang memblokir retry via unique, dan kunci
        // kanonis file ikut dibersihkan.
        Storage::fake('s3');
        $company = Company::factory()->create(['code' => 'KNS']);
        $otherCompany = Company::factory()->create(['code' => 'LNS']);
        $foreignBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'OTH']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $foreignBranch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $this->useCompanyContext($actor);
        $service = app(ProjectHandoverService::class);

        try {
            $service->recordPho((int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $actor);
            $this->fail('Harus melempar kegagalan attach (branch lintas company).');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, ProjectHandover::query()->count());
        $this->assertSame(0, DocumentAttachment::query()->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());

        $project->forceFill(['branch_id' => null])->saveQuietly();
        $pho = $service->recordPho((int) $project->id, '2026-05-01', $this->file('ba-pho.pdf'), $actor);
        $this->assertSame(ProjectHandover::TYPE_PHO, $pho->type);
        $this->assertSame(1, ProjectHandover::query()->count());
        $this->assertSame(1, $this->auditCount(ProjectHandover::class, (int) $pho->id, 'pho_recorded'));
    }

    private function file(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 120, 'application/pdf');
    }

    private function assertDomainCode(callable $callback, string $code): void
    {
        try {
            $callback();
            $this->fail("Harus melempar DomainException {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function auditCount(string $modelClass, int $recordId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', $modelClass)
            ->where('auditable_id', $recordId)
            ->where('event', $event)
            ->count();
    }

    private function openNcr(Company $company, Branch $branch, Project $project, User $actor): NonConformance
    {
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return NonConformance::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_item_id' => $item->id, 'status' => NonConformance::STATUS_OPEN, 'opened_by' => $actor->id,
        ]);
    }

    private function invoice(Company $company, Branch $branch, Project $project, Contract $contract, string $retentionAmount): Invoice
    {
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);

        return Invoice::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'opname_period_id' => $opname->id,
            'status' => Invoice::STATUS_APPROVED, 'currency_code' => 'IDR',
            'invoice_date' => '2026-04-05', 'retention_amount' => $retentionAmount,
        ]);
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
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 5,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);

        return [$company, $branch, $project, $actor];
    }
}

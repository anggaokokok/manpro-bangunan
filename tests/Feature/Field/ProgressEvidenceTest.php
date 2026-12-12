<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Field\Filament\Resources\Pages\CreateProgressEntry;
use App\Domains\Field\Filament\Resources\Pages\EditProgressEntry;
use App\Domains\Field\Filament\Resources\Pages\ViewProgressEntry;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Field\Services\ProgressEvidenceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Audit\Services\AuditLogger;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Platform\Support\CompanyContext;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ProgressEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_attach_evidence_stores_submitted_attachment_on_entry(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $entry = $this->draftEntry($report, $item, $actor, '10.0000');

        $attachment = app(ProgressEvidenceService::class)->attachEvidence(
            $entry->id, 'photo_during', UploadedFile::fake()->image('during.jpg'), $actor,
        );

        $this->assertSame('Submitted', $attachment->status);
        $this->assertSame(ProgressEntry::class, $attachment->attachable_type);
        $this->assertSame($entry->id, $attachment->attachable_id);
        $this->assertSame('photo_during', $attachment->type);
        $this->assertSame($actor->id, (int) $attachment->uploaded_by);
        $this->assertSame((int) $project->id, (int) $attachment->project_id);
        Storage::disk('s3')->assertExists($attachment->file_path);
        $this->assertMatchesRegularExpression(
            '#^documents/'.$company->id.'/\d{4}/\d{2}/[0-9a-f-]+\.[a-z0-9]+$#',
            $attachment->file_path,
        );

        // Satu audit per transisi mengikuti pola service existing:
        // `created` generik saat attach + `submitted` manual dari
        // DocumentAttachmentService::submit, tanpa baris updated.
        $this->assertSame(1, $this->attachmentAuditCount($attachment->id, 'created'));
        $this->assertSame(1, $this->attachmentAuditCount($attachment->id, 'submitted'));
        $this->assertSame(0, $this->attachmentAuditCount($attachment->id, 'updated'));
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_first_entry_without_before_photo_is_rejected_but_second_entry_is_not_gated(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);

        // Entry pertama RabItem, tanpa backup sama sekali: kode
        // pertama yang dilempar adalah PROGRESS_BACKUP_REQUIRED
        // (urutan pemeriksaan gate yang dikunci brief).
        $first = $this->draftEntry($report, $item, $actor, '10.0000');
        $this->assertGateCode($service, $first, 'PROGRESS_BACKUP_REQUIRED');

        $this->attach($service, $first, 'backup_quantity', $actor);
        $this->attach($service, $first, 'photo_during', $actor);
        $this->attach($service, $first, 'photo_after', $actor);

        $this->assertTrue($service->requiresBeforePhoto($first));
        $this->assertGateCode($service, $first, 'PROGRESS_PHOTO_BEFORE_REQUIRED');

        // Entry kedua sesudah yang pertama Submitted (forceFill
        // persis simulasi factory) tidak digate foto before.
        $first->forceFill(['status' => ProgressEntry::STATUS_SUBMITTED]);
        $first->saveQuietly();

        $second = $this->draftEntry($report, $item, $actor, '10.0000');
        $this->attach($service, $second, 'backup_quantity', $actor);
        $this->attach($service, $second, 'photo_during', $actor);
        $this->attach($service, $second, 'photo_after', $actor);

        $this->assertFalse($service->requiresBeforePhoto($second));
        $service->assertGateSatisfied($second);
        $this->assertTrue(true);
    }

    public function test_before_obligation_moves_after_group_rejection_releases_first_entry(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);

        // Entry pertama Submitted dalam satu kelompok opname
        // (periode nyata sejak FK penutup Task 4 ruling K1).
        $group = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id,
        ]);
        $first = $this->draftEntry($report, $item, $actor, '10.0000');
        $first->forceFill([
            'status' => ProgressEntry::STATUS_SUBMITTED,
            'opname_period_id' => $group->id,
        ]);
        $first->saveQuietly();

        // Entry kedua bebas before selama entry pertama Submitted.
        $second = $this->draftEntry($report, $item, $actor, '10.0000');
        $this->attach($service, $second, 'backup_quantity', $actor);
        $this->attach($service, $second, 'photo_during', $actor);
        $this->attach($service, $second, 'photo_after', $actor);

        $this->assertFalse($service->requiresBeforePhoto($second));
        $service->assertGateSatisfied($second);

        // Kelompok pertama ditolak: efek Task 5 mengembalikan entry
        // pertama ke Draft lepas kelompok (opname_period_id null)
        // lewat forceFill — kewajiban before berpindah ke entry
        // kedua (definisi dinamis preflight K7).
        $first->forceFill([
            'status' => ProgressEntry::STATUS_DRAFT,
            'opname_period_id' => null,
        ]);
        $first->saveQuietly();

        $this->assertTrue($service->requiresBeforePhoto($second));
        $this->assertGateCode($service, $second, 'PROGRESS_PHOTO_BEFORE_REQUIRED');
    }

    public function test_requires_before_photo_counts_same_group_draft_predecessor_only(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);

        // Predecessor Draft hanya dihitung bila sekelompok opname
        // dan tidak null dengan entry ini (definisi plan persis):
        // entry sekelompok sesudah yang pertama bukan entry
        // pertama (kewajiban di entry pertama kelompok), sedangkan
        // entry kelompok lain/tanpa kelompok tanpa predecessor
        // Submitted/Approved tetap entry pertama.
        // Dua kelompok opname nyata (FK penutup Task 4 ruling K1).
        $groupA = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id,
        ]);
        $groupB = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id,
        ]);
        $first = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT, $groupA->id);
        $sameGroup = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT, $groupA->id);
        $otherGroup = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT, $groupB->id);
        $ungrouped = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT, null);

        $this->assertTrue($service->requiresBeforePhoto($first));
        $this->assertFalse($service->requiresBeforePhoto($sameGroup));
        $this->assertTrue($service->requiresBeforePhoto($otherGroup));
        $this->assertTrue($service->requiresBeforePhoto($ungrouped));
    }

    public function test_draft_or_rejected_photos_do_not_satisfy_gate(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(ProgressEvidenceService::class);

        // Draft photo_during tidak cukup (backup Submitted).
        [$entryA] = $this->firstEntryWithItem($company, $branch, $project, $actor, '2026-03-05');
        $this->factoryAttachment($entryA, 'backup_quantity', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryA, 'photo_during', DocumentAttachment::STATUS_DRAFT, $actor);
        $this->factoryAttachment($entryA, 'photo_after', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryA, 'photo_before', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->assertGateCode($service, $entryA, 'PROGRESS_PHOTO_DURING_REQUIRED');

        // Rejected photo_after tidak cukup (during Submitted).
        [$entryB] = $this->firstEntryWithItem($company, $branch, $project, $actor, '2026-03-06');
        $this->factoryAttachment($entryB, 'backup_quantity', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryB, 'photo_during', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryB, 'photo_after', DocumentAttachment::STATUS_REJECTED, $actor);
        $this->factoryAttachment($entryB, 'photo_before', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->assertGateCode($service, $entryB, 'PROGRESS_PHOTO_AFTER_REQUIRED');

        // Superseded photo_before tidak cukup pada entry pertama.
        [$entryC] = $this->firstEntryWithItem($company, $branch, $project, $actor, '2026-03-07');
        $this->factoryAttachment($entryC, 'backup_quantity', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryC, 'photo_during', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entryC, 'photo_after', DocumentAttachment::STATUS_APPROVED, $actor);
        $this->factoryAttachment($entryC, 'photo_before', DocumentAttachment::STATUS_SUPERSEDED, $actor);
        $this->assertGateCode($service, $entryC, 'PROGRESS_PHOTO_BEFORE_REQUIRED');

        // Approved memenuhi gate yang sama persis (usableForGate).
        $this->factoryAttachment($entryC, 'photo_before', DocumentAttachment::STATUS_APPROVED, $actor);
        $service->assertGateSatisfied($entryC);
        $this->assertTrue(true);
    }

    public function test_attach_rejects_non_draft_entry_unknown_type_and_closed_project(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);
        $file = static fn (): UploadedFile => UploadedFile::fake()->image('bukti.jpg');

        // Entry non-Draft (Submitted) -> PROGRESS_EVIDENCE_NOT_ATTACHABLE.
        $submitted = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_SUBMITTED);

        try {
            $service->attachEvidence($submitted->id, 'photo_during', $file(), $actor);
            $this->fail('Attach pada entry Submitted harus PROGRESS_EVIDENCE_NOT_ATTACHABLE.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_EVIDENCE_NOT_ATTACHABLE', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());

        // Tipe di luar keempat tipe bukti -> ValidationException
        // field `type` (termasuk tipe valid TYPES lain seperti
        // shop_drawing yang bukan bukti progres).
        $draft = $this->draftEntry($report, $item, $actor, '10.0000');

        foreach (['shop_drawing', 'bogus'] as $unknownType) {
            try {
                $service->attachEvidence($draft->id, $unknownType, $file(), $actor);
                $this->fail("Tipe {$unknownType} harus ValidationException field type.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('type', $e->errors());
            }
            $this->assertSame([], Storage::disk('s3')->allFiles());
        }

        // Proyek Closed -> PROJECT_CLOSED.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $closedItem = $this->rabItem($company, $branch, $closedProject);
        $closedReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $closedProject->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-05', 'status' => DailyReport::STATUS_DRAFT,
        ]);
        $closedEntry = ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $closedProject->id, 'daily_report_id' => $closedReport->id,
            'rab_item_id' => $closedItem->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => '2026-03-05',
        ]);

        try {
            $service->attachEvidence($closedEntry->id, 'photo_during', $file(), $actor);
            $this->fail('Attach pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)
            ->whereIn('attachable_id', [$submitted->id, $draft->id, $closedEntry->id])
            ->count());
    }

    public function test_attach_evidence_report_status_precondition_from_ruling_k8(): void
    {
        // Ruling preflight K8 (bukan teks brief Task 3): attach
        // hanya untuk entry Draft pada DailyReport Draft|Submitted
        // (bukan Locked).
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(ProgressEvidenceService::class);
        $file = static fn (): UploadedFile => UploadedFile::fake()->image('bukti.jpg');

        $submittedReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-05', 'status' => DailyReport::STATUS_SUBMITTED,
        ]);
        $onSubmitted = $this->recordEntry($company, $branch, $project, $actor, $submittedReport, $item, '10.0000', ProgressEntry::STATUS_DRAFT);

        $attachment = $service->attachEvidence($onSubmitted->id, 'photo_after', $file(), $actor);
        $this->assertSame('Submitted', $attachment->status);
        Storage::disk('s3')->assertExists($attachment->file_path);

        $lockedReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'reported_by' => $actor->id,
            'report_date' => '2026-03-06', 'status' => DailyReport::STATUS_LOCKED,
        ]);
        $onLocked = $this->recordEntry($company, $branch, $project, $actor, $lockedReport, $item, '10.0000', ProgressEntry::STATUS_DRAFT);
        $filesBefore = Storage::disk('s3')->allFiles();

        try {
            $service->attachEvidence($onLocked->id, 'photo_after', $file(), $actor);
            $this->fail('Attach pada entry Draft di laporan Locked harus PROGRESS_EVIDENCE_NOT_ATTACHABLE.');
        } catch (DomainException $e) {
            $this->assertSame('PROGRESS_EVIDENCE_NOT_ATTACHABLE', $e->getMessage());
        }
        $this->assertSame($filesBefore, Storage::disk('s3')->allFiles());
    }

    public function test_attach_failure_after_store_cleans_canonical_key(): void
    {
        // Cara terkonfirmasi yang dikunci brief: aktor di luar
        // scope ditolak SEBELUM storeFile(), sehingga tidak ada
        // kunci kanonis maupun direktori documents yang lahir
        // (cleanup kunci kanonis bila attach() gagal sesudah
        // storeFile tetap diimplementasi mengikuti pola
        // ShopDrawingService).
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $entry = $this->draftEntry($report, $item, $actor, '10.0000');
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $outsideActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $this->useCompanyContext($outsideActor);

        try {
            app(ProgressEvidenceService::class)->attachEvidence(
                $entry->id, 'photo_during', UploadedFile::fake()->image('during.jpg'), $outsideActor,
            );
            $this->fail('Aktor di luar scope strict harus AuthorizationException sebelum storeFile.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)
            ->where('attachable_id', $entry->id)
            ->count());
    }

    public function test_gate_satisfied_does_not_enforce_shop_drawing_gate(): void
    {
        // Ruling fix round 1/5: brief MENANG atas rasional awal
        // task ini — assertGateSatisfied HANYA memeriksa bukti
        // foto/backup. Entry bukti-lengkap pada item berflag
        // shop drawing TANPA shop drawing apa pun tetap lolos
        // assertGateSatisfied; gate shop drawing adalah langkah
        // pemanggil terpisah (Task 4/5 memanggil
        // ShopDrawingService::assertWorkAllowed sendiri).
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project, flagged: true);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT);

        foreach (['backup_quantity', 'photo_during', 'photo_after', 'photo_before'] as $type) {
            $this->factoryAttachment($entry, $type, DocumentAttachment::STATUS_SUBMITTED, $actor);
        }

        $service->assertGateSatisfied($entry);
        $this->assertTrue(true);

        // Pemanggil terpisah memang menolak item berflag ini
        // saat tidak ada shop drawing Approved — bukti separasi
        // langkah, bukan penegakan di dalam assertGateSatisfied.
        $this->assertFalse(app(ShopDrawingService::class)->gateAllowsWork((int) $item->id));

        try {
            app(ShopDrawingService::class)->assertWorkAllowed((int) $item->id);
            $this->fail('assertWorkAllowed pemanggil harus menolak item berflag tanpa drawing Approved.');
        } catch (DomainException $e) {
            $this->assertSame('SHOP_DRAWING_NOT_APPROVED', $e->getMessage());
        }
    }

    public function test_attach_failure_after_store_file_cleans_canonical_key_and_creates_no_row(): void
    {
        // Kegagalan attach() SESUDAH storeFile() di jalur
        // attachEvidence wajib membersihkan kunci kanonis dan
        // tidak menyisakan baris attachment baru (pola cleanup
        // ShopDrawingService di ProgressEvidenceService).
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $entry = $this->draftEntry($report, $item, $actor, '10.0000');

        $failingAttach = new class(app(DocumentNumberService::class), app(AuditLogger::class), app(CompanyContext::class)) extends DocumentAttachmentService
        {
            public function attach(string $attachableType, int $attachableId, string $type, string $filePath,
                int $uploadedBy, ?string $issuer = null, ?string $projectCode = null,
                ?int $branchId = null, ?int $projectId = null): DocumentAttachment
            {
                throw new DomainException('ATTACH_FAILURE_INJECTED');
            }
        };
        $this->app->instance(DocumentAttachmentService::class, $failingAttach);

        try {
            app(ProgressEvidenceService::class)->attachEvidence(
                $entry->id, 'photo_during', UploadedFile::fake()->image('during.jpg'), $actor,
            );
            $this->fail('attachEvidence harus meneruskan kegagalan attach() sesudah storeFile.');
        } catch (DomainException $e) {
            $this->assertSame('ATTACH_FAILURE_INJECTED', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)
            ->where('attachable_id', $entry->id)
            ->count());
    }

    public function test_mark_required_photos_approved_only_marks_required_types(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $service = app(ProgressEvidenceService::class);

        // Entry pertama: before+during+after Submitted wajib
        // Approved; backup tidak disentuh; yang sudah Approved
        // dan yang masih Draft dilewati diam-diam.
        $first = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT);
        $before = $this->factoryAttachment($first, 'photo_before', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $during = $this->factoryAttachment($first, 'photo_during', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $after = $this->factoryAttachment($first, 'photo_after', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $backup = $this->factoryAttachment($first, 'backup_quantity', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $alreadyApproved = $this->factoryAttachment($first, 'photo_before', DocumentAttachment::STATUS_APPROVED, $actor);
        $draftDuring = $this->factoryAttachment($first, 'photo_during', DocumentAttachment::STATUS_DRAFT, $actor);

        $service->markRequiredPhotosApproved($first, (int) $actor->id);

        $this->assertSame('Approved', $before->fresh()->status);
        $this->assertSame($actor->id, (int) $before->fresh()->approved_by);
        $this->assertSame('Approved', $during->fresh()->status);
        $this->assertSame('Approved', $after->fresh()->status);
        $this->assertSame('Submitted', $backup->fresh()->status);
        $this->assertSame('Approved', $alreadyApproved->fresh()->status);
        $this->assertSame('Draft', $draftDuring->fresh()->status);
        $this->assertSame(1, $this->attachmentAuditCount($before->id, 'approved'));

        // Entry kedua (bukan pertama): before Submitted tidak
        // disentuh, during/after tetap Approved.
        $first->forceFill(['status' => ProgressEntry::STATUS_SUBMITTED]);
        $first->saveQuietly();
        $second = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT);
        $secondBefore = $this->factoryAttachment($second, 'photo_before', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $secondDuring = $this->factoryAttachment($second, 'photo_during', DocumentAttachment::STATUS_SUBMITTED, $actor);

        $service->markRequiredPhotosApproved($second, (int) $actor->id);

        $this->assertSame('Submitted', $secondBefore->fresh()->status);
        $this->assertSame('Approved', $secondDuring->fresh()->status);
    }

    public function test_filament_create_progress_entry_with_evidence_files_attaches_submitted(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $actor->givePermissionTo(['field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update']);
        $this->actingAs($actor);

        Livewire::test(CreateProgressEntry::class)
            ->fillForm([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-05',
                'period_volume' => '25.0000',
                'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 120, 'application/pdf'),
                'photo_during' => UploadedFile::fake()->image('during.jpg'),
                'photo_after' => UploadedFile::fake()->image('after.jpg'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = ProgressEntry::query()->sole();
        $attachments = $entry->attachments()->get();

        $this->assertSame(['backup_quantity', 'photo_after', 'photo_during'], $attachments->pluck('type')->sort()->values()->all());
        foreach ($attachments as $attachment) {
            $this->assertSame('Submitted', $attachment->status);
            Storage::disk('s3')->assertExists($attachment->file_path);
        }
        // Temp FileUpload dibersihkan page: tepat kunci kanonis.
        $this->assertSame(3, count(Storage::disk('s3')->allFiles()));
        $this->assertSame($attachments->pluck('file_path')->sort()->values()->all(), collect(Storage::disk('s3')->allFiles())->sort()->values()->all());
    }

    public function test_filament_edit_progress_entry_with_evidence_file_attaches_submitted(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $actor->givePermissionTo(['field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update']);
        $this->actingAs($actor);
        $entry = $this->draftEntry($report, $item, $actor, '10.0000');

        Livewire::test(EditProgressEntry::class, ['record' => $entry->id])
            ->fillForm([
                'daily_report_id' => $report->id,
                'rab_item_id' => $item->id,
                'progress_date' => '2026-03-04',
                'period_volume' => '15.5000',
                'notes' => 'Hasil edit form',
                'photo_after' => UploadedFile::fake()->image('after.jpg'),
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $entry->fresh();
        $this->assertSame('15.5000', $fresh->period_volume);
        $attachment = $fresh->attachments()->where('type', 'photo_after')->sole();
        $this->assertSame('Submitted', $attachment->status);
        Storage::disk('s3')->assertExists($attachment->file_path);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_filament_view_progress_entry_shows_attachments_by_type_and_status(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, '2026-03-05');
        $actor->givePermissionTo(['field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update']);
        $this->actingAs($actor);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT);
        $this->factoryAttachment($entry, 'backup_quantity', DocumentAttachment::STATUS_SUBMITTED, $actor);
        $this->factoryAttachment($entry, 'photo_before', DocumentAttachment::STATUS_APPROVED, $actor);
        $this->factoryAttachment($entry, 'photo_during', DocumentAttachment::STATUS_DRAFT, $actor);

        Livewire::test(ViewProgressEntry::class, ['record' => $entry->id])
            ->assertSee('backup_quantity')
            ->assertSee('photo_before')
            ->assertSee('photo_during')
            ->assertSee('Submitted')
            ->assertSee('Approved')
            ->assertSee('Draft');
    }

    private function assertGateCode(ProgressEvidenceService $service, ProgressEntry $entry, string $code): void
    {
        try {
            $service->assertGateSatisfied($entry);
            $this->fail("Gate harus melempar {$code}.");
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function attach(ProgressEvidenceService $service, ProgressEntry $entry, string $type, User $actor): DocumentAttachment
    {
        return $service->attachEvidence($entry->id, $type, UploadedFile::fake()->image($type.'.jpg'), $actor);
    }

    private function factoryAttachment(ProgressEntry $entry, string $type, string $status, User $actor): DocumentAttachment
    {
        $revisionNumber = (int) (DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)
            ->where('attachable_id', $entry->id)
            ->where('type', $type)
            ->max('revision_number') ?? 0) + 1;

        return DocumentAttachment::factory()->create([
            'company_id' => $entry->company_id, 'branch_id' => $entry->branch_id,
            'project_id' => $entry->project_id,
            'attachable_type' => ProgressEntry::class, 'attachable_id' => $entry->id,
            'type' => $type, 'status' => $status, 'uploaded_by' => $actor->id,
            'revision_number' => $revisionNumber,
        ]);
    }

    private function attachmentAuditCount(int $attachmentId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', DocumentAttachment::class)
            ->where('auditable_id', $attachmentId)
            ->where('event', $event)
            ->count();
    }

    /**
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

    private function rabItem(Company $company, Branch $branch, Project $project, bool $flagged = false): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'requires_shop_drawing' => $flagged,
        ]);
    }

    private function draftReport(Company $company, Branch $branch, Project $project, User $actor, string $date): DailyReport
    {
        return app(DailyReportService::class)->create([
            'project_id' => $project->id,
            'report_date' => $date,
        ], $actor);
    }

    private function draftEntry(DailyReport $report, RabItem $item, User $actor, string $volume): ProgressEntry
    {
        return app(ProgressEntryService::class)->create([
            'daily_report_id' => $report->id,
            'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05',
            'period_volume' => $volume,
        ], $actor);
    }

    private function recordEntry(Company $company, Branch $branch, Project $project, User $actor, DailyReport $report, RabItem $item, string $volume, string $status, ?int $opnamePeriodId = null): ProgressEntry
    {
        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => $status, 'period_volume' => $volume,
            'progress_date' => '2026-03-05', 'opname_period_id' => $opnamePeriodId,
        ]);
    }

    /**
     * Entry factory pada item baru (atau item bersama bila
     * diberikan) agar tidak ada predecessor lintas sub-skenario
     * dalam satu RabItem yang sama.
     *
     * @return array{ProgressEntry, RabItem}
     */
    private function firstEntryWithItem(Company $company, Branch $branch, Project $project, User $actor, string $date, ?RabItem $sharedItem = null): array
    {
        $item = $sharedItem ?? $this->rabItem($company, $branch, $project);
        $report = $this->draftReport($company, $branch, $project, $actor, $date);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $report, $item, '10.0000', ProgressEntry::STATUS_DRAFT);

        return [$entry, $item];
    }
}

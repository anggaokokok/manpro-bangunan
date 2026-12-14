<?php

namespace Tests\Feature\Quality;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Filament\Resources\Pages\CreateLabTest;
use App\Domains\Quality\Filament\Resources\Pages\ListLabTests;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Services\LabTestService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class LabTestTest extends TestCase
{
    use RefreshDatabase;

    public function test_record_result_posts_pass_with_lab_result_attachment(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);

        $lab = app(LabTestService::class)->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);
        $attachment = app(LabTestService::class)->attachResult(
            $lab->id, UploadedFile::fake()->create('lab.pdf'), $actor, 'Lab Penguji',
        );
        $this->assertSame('lab_result', $attachment->type);
        $this->assertSame('Submitted', $attachment->status);
        $this->assertSame(LabTest::class, $attachment->attachable_type);

        $recorded = app(LabTestService::class)->recordResult($lab->id, [
            'test_date' => '2026-03-15', 'result_value' => '28.5',
            'result_unit' => 'MPa', 'result_status' => 'Pass',
            'external_certificate_number' => 'LAB-EXT-0042',
        ], $actor);

        $this->assertSame('Recorded', $recorded->status);
        $this->assertSame('28.5000', $recorded->result_value);
        $this->assertSame('Pass', $recorded->result_status);
        $this->assertSame('MPa', $recorded->result_unit);
        $this->assertSame('LAB-EXT-0042', $recorded->external_certificate_number);
        $this->assertSame($actor->id, $recorded->tested_by);
        $this->assertNotNull($recorded->tested_at);
        $this->assertSame('Pass', app(LabTestService::class)->gateResultForEntry($entry));
        // Nomor eksternal tidak pernah menjadi nomor sistem: kolom number
        // tidak ada pada lab_tests dan register attachment tetap bucket-nya.
        $this->assertFalse(array_key_exists('number', $recorded->getAttributes()));
        $this->assertSame(1, $this->labAuditCount($lab->id, 'result_recorded'));
        $this->assertSame(0, $this->labAuditCount($lab->id, 'updated'));
    }

    public function test_labtest_is_frozen_after_recorded(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(LabTestService::class);

        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Soil',
            'sample_date' => '2026-03-08',
        ], $actor);
        $service->attachResult($lab->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        $service->recordResult($lab->id, [
            'test_date' => '2026-03-15', 'result_value' => '95.0000',
            'result_unit' => '%', 'result_status' => 'Fail',
        ], $actor);

        $this->assertDomainCode(
            fn () => $service->updateDraft($lab->id, [
                'rab_item_id' => $item->id, 'test_type' => 'Concrete',
                'sample_date' => '2026-03-09',
            ], $actor),
            'LAB_TEST_NOT_DRAFT',
        );
        $this->assertDomainCode(
            fn () => $service->attachResult($lab->id, UploadedFile::fake()->create('lab2.pdf'), $actor),
            'LAB_TEST_NOT_ATTACHABLE',
        );
        $this->assertDomainCode(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '2026-03-15', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Pass',
            ], $actor),
            'LAB_TEST_NOT_DRAFT',
        );

        $this->assertSame(1, $lab->fresh()->attachments()->count());
        $this->assertSame(1, count(Storage::disk('s3')->allFiles()));
        $this->assertSame('Fail', $lab->fresh()->result_status);
    }

    public function test_record_result_validates_dates_value_and_status_without_threshold(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(LabTestService::class);

        foreach (['2.85e1', '28,5', '-1', '14.00001', '+14', '1e3'] as $badValue) {
            $lab = $service->create([
                'rab_item_id' => $item->id, 'test_type' => 'Concrete',
                'sample_date' => '2026-03-08',
            ], $actor);
            $this->assertValidationField(
                fn () => $service->recordResult($lab->id, [
                    'test_date' => '2026-03-15', 'result_value' => $badValue,
                    'result_unit' => 'MPa', 'result_status' => 'Pass',
                ], $actor),
                'result_value',
            );
        }

        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);

        $this->assertValidationField(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '2026-03-07', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Pass',
            ], $actor),
            'test_date',
        );
        $this->assertValidationField(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '2026-03-15', 'result_value' => '28.5',
                'result_unit' => '  ', 'result_status' => 'Pass',
            ], $actor),
            'result_unit',
        );
        $this->assertValidationField(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '2026-03-15', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Ok',
            ], $actor),
            'result_status',
        );
        $this->assertValidationField(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '10/03/2026', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Pass',
            ], $actor),
            'test_date',
        );

        // '14.0000' berstatus Pass DITERIMA — membuktikan tidak ada
        // ambang otomatis (nilai uji tidak dibandingkan ke angka mana pun).
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $recorded = $service->recordResult($lab->id, [
            'test_date' => '2026-03-15', 'result_value' => '14.0000',
            'result_unit' => 'MPa', 'result_status' => 'Pass',
        ], $actor);
        $this->assertSame('14.0000', $recorded->result_value);
        $this->assertSame('Pass', $recorded->result_status);
    }

    public function test_record_result_requires_open_period(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(LabTestService::class);
        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);
        $result = [
            'test_date' => '2026-03-15', 'result_value' => '28.5',
            'result_unit' => 'MPa', 'result_status' => 'Pass',
        ];

        $this->assertDomainCode(
            fn () => $service->recordResult($lab->id, $result, $actor),
            'PERIOD_NOT_DEFINED',
        );
        $this->assertSame('Draft', $lab->fresh()->status);
        $this->assertNull($lab->fresh()->result_status);

        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_CLOSED);

        $this->assertDomainCode(
            fn () => $service->recordResult($lab->id, $result, $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame('Draft', $lab->fresh()->status);
        $this->assertNull($lab->fresh()->result_status);
        $this->assertSame(0, $this->labAuditCount($lab->id, 'result_recorded'));

        // Create Draft pada periode Closed yang sama tetap boleh (bukan posting).
        $draft = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);
        $this->assertSame('Draft', $draft->status);
    }

    public function test_lab_assignment_validation(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $otherItem = $this->rabItem($company, $branch, $project);
        $entryOfOtherItem = $this->progressEntry($company, $branch, $project, $actor, $otherItem);
        $service = app(LabTestService::class);

        $archivedItem = $this->rabItem($company, $branch, $project);
        $archivedItem->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $archivedItem->id, 'test_type' => 'Concrete',
                'sample_date' => '2026-03-08',
            ], $actor),
            'LAB_TEST_RAB_ITEM_NOT_USABLE',
        );

        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'progress_entry_id' => $entryOfOtherItem->id,
                'test_type' => 'Concrete', 'sample_date' => '2026-03-08',
            ], $actor),
            'LAB_TEST_PROGRESS_ENTRY_MISMATCH',
        );

        $trashedEntry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $trashedEntry->delete();
        $this->assertDomainCode(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'progress_entry_id' => $trashedEntry->id,
                'test_type' => 'Concrete', 'sample_date' => '2026-03-08',
            ], $actor),
            'LAB_TEST_PROGRESS_ENTRY_MISMATCH',
        );

        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'test_type' => 'Timber',
                'sample_date' => '2026-03-08',
            ], $actor),
            'test_type',
        );
        $this->assertValidationField(
            fn () => $service->create([
                'rab_item_id' => $item->id, 'test_type' => 'Concrete',
                'sample_date' => '2026-02-30',
            ], $actor),
            'sample_date',
        );

        $otherCompanyUser = User::factory()->create(['company_id' => Company::factory()->create()->id]);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);
        $this->assertValidationField(
            fn () => $service->recordResult($lab->id, [
                'test_date' => '2026-03-15', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Pass',
                'tested_by' => $otherCompanyUser->id,
            ], $actor),
            'tested_by',
        );

        // Sampel boleh dicatat untuk item tanpa flag (gate Task 4 yang
        // membaca flag requires_lab_test, bukan service ini).
        $unflagged = $this->rabItem($company, $branch, $project, false);
        $labUnflagged = $service->create([
            'rab_item_id' => $unflagged->id, 'test_type' => 'Aggregate',
            'sample_date' => '2026-03-08',
        ], $actor);
        $this->assertSame('Draft', $labUnflagged->status);
    }

    public function test_attach_result_only_lab_result_type_on_draft(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $service = app(LabTestService::class);

        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);

        // Sertifikat material (Tahap 4) adalah tipe berbeda dan bukan
        // milik LabTest: relasi attachments() terfilter lab_result saja.
        DocumentAttachment::query()->create([
            'company_id' => (int) $company->id, 'branch_id' => (int) $branch->id,
            'attachable_type' => LabTest::class, 'attachable_id' => (int) $lab->id,
            'type' => 'material_certificate', 'file_path' => 'documents/cert.pdf',
            'original_name' => 'cert.pdf', 'uploaded_by' => (int) $actor->id,
            'status' => 'Submitted', 'register_number' => 'CERT-1', 'revision_number' => 1,
        ]);

        $attachment = $service->attachResult($lab->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        $this->assertSame('lab_result', $attachment->type);
        $this->assertSame(1, $lab->fresh()->attachments()->count());
        $this->assertSame('lab_result', $lab->fresh()->attachments()->sole()->type);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(
            fn () => $service->attachResult($lab->id, UploadedFile::fake()->create('lab2.pdf'), $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(1, count(Storage::disk('s3')->allFiles()));
        $this->assertSame(1, $lab->fresh()->attachments()->count());
    }

    public function test_gate_result_precedence_fail_blocks_despite_earlier_pass(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entryA = $this->progressEntry($company, $branch, $project, $actor, $item);
        $entryB = $this->progressEntry($company, $branch, $project, $actor, $item);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $service = app(LabTestService::class);
        $resultPass = [
            'test_date' => '2026-03-15', 'result_value' => '28.5',
            'result_unit' => 'MPa', 'result_status' => 'Pass',
        ];

        // Pass spesifik entryA tanpa bukti lab_result: belum memenuhi.
        $passNoEvidence = $service->create([
            'rab_item_id' => $item->id, 'progress_entry_id' => $entryA->id,
            'test_type' => 'Concrete', 'sample_date' => '2026-03-08',
        ], $actor);
        $service->recordResult($passNoEvidence->id, $resultPass, $actor);
        $this->assertNull($service->gateResultForEntry($entryA));
        $this->assertNull($service->gateResultForEntry($entryB));

        // Pass spesifik entryA DENGAN bukti Submitted hanya memenuhi entryA.
        $pass = $service->create([
            'rab_item_id' => $item->id, 'progress_entry_id' => $entryA->id,
            'test_type' => 'Concrete', 'sample_date' => '2026-03-08',
        ], $actor);
        $service->attachResult($pass->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        $service->recordResult($pass->id, $resultPass, $actor);
        $this->assertSame('Pass', $service->gateResultForEntry($entryA));
        $this->assertNull($service->gateResultForEntry($entryB));

        // Fail covering umum fail-closed: memblokir walau ada Pass berbukti.
        $fail = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Soil',
            'sample_date' => '2026-03-08',
        ], $actor);
        $service->recordResult($fail->id, [
            'test_date' => '2026-03-15', 'result_value' => '80.0000',
            'result_unit' => '%', 'result_status' => 'Fail',
        ], $actor);
        $this->assertSame('Fail', $service->gateResultForEntry($entryA));
        $this->assertSame('Fail', $service->gateResultForEntry($entryB));

        // Bukti Draft (bukan Submitted/Approved) tidak memenuhi Pass.
        $item2 = $this->rabItem($company, $branch, $project);
        $entryC = $this->progressEntry($company, $branch, $project, $actor, $item2);
        $draftEvidence = $service->create([
            'rab_item_id' => $item2->id, 'test_type' => 'Aggregate',
            'sample_date' => '2026-03-08',
        ], $actor);
        $attachment = $service->attachResult($draftEvidence->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        $attachment->forceFill(['status' => 'Draft'])->saveQuietly();
        $service->recordResult($draftEvidence->id, $resultPass, $actor);
        $this->assertNull($service->gateResultForEntry($entryC));

        // Draft apa pun tidak memenuhi/memblokir.
        $this->assertNull($service->gateResultForEntry($this->progressEntry($company, $branch, $project, $actor, $item2)));
    }

    public function test_filament_create_lab_test_with_lab_result_attaches_submitted(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $entry = $this->progressEntry($company, $branch, $project, $actor, $item);
        $actor->givePermissionTo([
            'quality.lab-tests.view', 'quality.lab-tests.create', 'quality.lab-tests.update',
        ]);
        $this->actingAs($actor);

        Livewire::test(CreateLabTest::class)
            ->fillForm([
                'rab_item_id' => $item->id,
                'progress_entry_id' => $entry->id,
                'test_type' => 'Concrete',
                'sample_date' => '2026-03-08',
                'lab_result' => UploadedFile::fake()->create('lab.pdf', 120, 'application/pdf'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $lab = LabTest::query()->sole();
        $this->assertSame('Draft', $lab->status);
        $this->assertSame((int) $entry->id, (int) $lab->progress_entry_id);
        $attachment = $lab->attachments()->sole();
        $this->assertSame('lab_result', $attachment->type);
        $this->assertSame('Submitted', $attachment->status);
        Storage::disk('s3')->assertExists($attachment->file_path);
        $this->assertSame([$attachment->file_path], Storage::disk('s3')->allFiles());
    }

    public function test_filament_record_result_action_records_lab_result(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $this->openPeriod($company, $branch, $project, ProjectPeriod::STATUS_OPEN);
        $actor->givePermissionTo([
            'quality.lab-tests.view', 'quality.lab-tests.create', 'quality.lab-tests.update',
        ]);
        $this->actingAs($actor);

        $lab = app(LabTestService::class)->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => '2026-03-08',
        ], $actor);

        Livewire::test(ListLabTests::class)
            ->callTableAction('recordResult', $lab, data: [
                'test_date' => '2026-03-15',
                'result_value' => '28.5',
                'result_unit' => 'MPa',
                'result_status' => 'Pass',
                'external_certificate_number' => 'LAB-EXT-0099',
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $lab->fresh();
        $this->assertSame('Recorded', $fresh->status);
        $this->assertSame('Pass', $fresh->result_status);
        // SQLite mengembalikan kolom decimal sebagai 28.5 pada
        // fresh read; normalkan ke skala 4 yang sama dengan
        // penyimpanan bcmath di service (Postgres: '28.5000').
        $this->assertSame('28.5000', bcadd((string) $fresh->result_value, '0', 4));
        $this->assertSame($actor->id, $fresh->tested_by);
        $this->assertSame('LAB-EXT-0099', $fresh->external_certificate_number);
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

    private function assertValidationField(callable $callback, string $field): void
    {
        try {
            $callback();
            $this->fail("Harus melempar ValidationException field {$field}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function labAuditCount(int $labTestId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', LabTest::class)
            ->where('auditable_id', $labTestId)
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

    private function rabItem(Company $company, Branch $branch, Project $project, bool $requiresLab = true): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'requires_lab_test' => $requiresLab,
        ]);
    }

    private function progressEntry(Company $company, Branch $branch, Project $project, User $actor, RabItem $item): ProgressEntry
    {
        $report = DailyReport::query()
            ->where('project_id', $project->id)
            ->whereDate('report_date', '2026-03-05')
            ->first()
            ?? DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'reported_by' => $actor->id,
                'report_date' => '2026-03-05',
            ]);

        return ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => '2026-03-05',
        ]);
    }

    private function openPeriod(Company $company, Branch $branch, Project $project, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => $status,
        ]);
    }
}

<?php

namespace Tests\Feature\Quality;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\ManpowerEntry;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\FieldHR\Policies\PayrollEntryPolicy;
use App\Domains\FieldHR\Services\AttendanceService;
use App\Domains\FieldHR\Services\PayrollEntryService;
use App\Domains\HSE\Models\Incident;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\HSE\Services\IncidentService;
use App\Domains\HSE\Services\SafetyInspectionService;
use App\Domains\HSE\Services\ToolboxMeetingService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Policies\LabTestPolicy;
use App\Domains\Quality\Policies\QualityInspectionPolicy;
use App\Domains\Quality\Services\LabTestService;
use App\Domains\Quality\Services\NonConformanceService;
use App\Domains\Quality\Services\QualityInspectionService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 6 (spec §12) pada proyek contoh:
 * item berflag lab/QC dengan hasil/NCR yang memblokir tidak dapat
 * melewati gerbang opname yang ada (submit + final; termin adalah
 * Tahap 7), dan K3 + SDM tercatat end-to-end lewat service nyata.
 *
 * Dua adaptasi urutan terhadap pseudocode brief, keduanya karena
 * semantik yang sudah dipin per-task (bukan gap wiring):
 * - BA dilampirkan saat inspeksi masih Draft lalu Accepted dicatat
 *   (inspeksi beku sesudah Recorded; Task 1). "Accepted tanpa BA"
 *   dibuktikan inspeksi pertama, lalu inspeksi kedua ber-BA
 *   Submitted meloloskan QC.
 * - Fail covering bersifat fail-closed terminal per item: satu
 *   lab Fail memblokir walau ada Pass sesudahnya (Task 2/4), jadi
 *   tidak ada urutan Fail -> Pass pada item yang sama yang dapat
 *   lolos. Pembuktian LAB_TEST_FAILED dilakukan pada item/entry
 *   probe terpisah (April) di proyek contoh yang sama; item utama
 *   kemudian Pass ber-`lab_result` dan lolos submit.
 */
class TahapEnamEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Storage::fake('s3');
    }

    public function test_tahap6_criteria_flagged_item_blocked_until_quality_lab_and_ncr_clear(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $this->periodRow($company, $branch, $project, 4);

        // Proyek contoh: RabItem berflag QC+lab pada revisi Approved,
        // entry lengkap foto/backup, periode Open, chain opname siap.
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05');
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        // 1) Tanpa inspeksi/lab -> submit: QUALITY_INSPECTION_REQUIRED.
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );
        $this->assertSame('Draft', $entry->fresh()->status);
        $this->assertSame('Draft', $period->fresh()->status);

        // 2a) Accepted TANPA BA -> tetap REQUIRED.
        $acceptedNoBa = $this->recordInspection($item, $actor, 'Accepted', '2026-03-09', false);
        $this->assertSame('Accepted', $acceptedNoBa->result);
        $this->assertSame(0, $acceptedNoBa->attachments()->count());
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'QUALITY_INSPECTION_REQUIRED',
        );

        // 2b) Inspeksi kedua: BA signed_minutes Submitted (dilampirkan
        // saat Draft) lalu Accepted -> lanjut ke lab: LAB_TEST_REQUIRED.
        $acceptedWithBa = $this->recordInspection($item, $actor, 'Accepted', '2026-03-10', true);
        $ba = $acceptedWithBa->attachments()->where('type', 'signed_minutes')->sole();
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $ba->status);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'LAB_TEST_REQUIRED',
        );

        // 3a) Lab Fail tercatat (item/entry probe April) ->
        // LAB_TEST_FAILED; kelompok probe tetap Draft.
        $probeItem = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $probeEntry = $this->recordEntry($company, $branch, $project, $actor, $probeItem, '2026-04-05');
        $this->recordInspection($probeItem, $actor, 'Accepted', '2026-04-10', true);
        $this->recordLab($probeItem, $actor, 'Fail', '2026-04-08', '2026-04-12', false);
        $probePeriod = $this->groupWith($probeEntry, '2026-04-01', '2026-04-30', $actor);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($probePeriod->id, $actor),
            'LAB_TEST_FAILED',
        );
        $this->assertSame('Draft', $probeEntry->fresh()->status);
        $this->assertSame('Draft', $probePeriod->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)->where('subject_id', $probePeriod->id)->count());

        // 3b) Item utama: Lab Pass + lab_result Submitted -> submit lolos.
        $lab = $this->recordLab($item, $actor, 'Pass', '2026-03-08', '2026-03-12', true);
        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        $this->assertSame('Submitted', $period->fresh()->status);
        $this->assertSame('Submitted', $entry->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);

        // 4) NCR Open terbit sesudah submit -> approve final ditolak
        // NONCONFORMANCE_OPEN (kelompok/entry tetap Submitted).
        // NCR pertama proyek contoh: bucket nomornya sendiri.
        $ncr = $this->openNcr($item, $actor, '2026-03-15');
        $this->assertSame('KNS-JKT-PRJ001-NCR-2026-000001', $ncr->number);
        $this->assertFinalBlocked($period, $entry, $request, $checker, 'NONCONFORMANCE_OPEN');

        // 5) NCR ditutup (corrective_action + closed_date) -> approve
        // final berhasil; entry Approved.
        app(NonConformanceService::class)->close($ncr->id, [
            'corrective_action' => 'Perbaiki dan uji ulang.',
            'closed_date' => '2026-03-16',
        ], $actor);
        app(ApprovalService::class)->approve($request->id, $checker->id);
        $this->assertSame('Approved', $period->fresh()->status);
        $this->assertSame('Approved', $entry->fresh()->status);
        $this->assertSame($checker->id, $entry->fresh()->verified_by);
        $this->assertSame('10.0000', $entry->fresh()->cumulative_volume);

        // Assert telusur: entry -> RabItem berflag, inspeksi Accepted
        // + BA signed_minutes Submitted, LabTest Pass + lab_result
        // Submitted, NCR Closed dengan corrective_action terisi.
        $traced = $entry->fresh();
        $this->assertSame($item->id, (int) $traced->rab_item_id);
        $this->assertSame($item->id, (int) $traced->rabItem->id);
        $this->assertTrue((bool) $traced->rabItem->requires_qc_inspection);
        $this->assertTrue((bool) $traced->rabItem->requires_lab_test);
        $this->assertSame('Accepted', $acceptedWithBa->fresh()->result);
        $this->assertSame(QualityInspection::STATUS_RECORDED, $acceptedWithBa->fresh()->status);
        $this->assertSame(
            DocumentAttachment::STATUS_SUBMITTED,
            $acceptedWithBa->attachments()->where('type', 'signed_minutes')->sole()->status,
        );
        $this->assertSame('Pass', $lab->fresh()->result_status);
        $this->assertSame(LabTest::STATUS_RECORDED, $lab->fresh()->status);
        $this->assertSame(
            DocumentAttachment::STATUS_SUBMITTED,
            $lab->attachments()->where('type', 'lab_result')->sole()->status,
        );
        $this->assertSame(NonConformance::STATUS_CLOSED, $ncr->fresh()->status);
        $this->assertSame('Perbaiki dan uji ulang.', $ncr->fresh()->corrective_action);
    }

    public function test_tahap6_k3_and_field_hr_recorded_end_to_end(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3);
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $subcontractor = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        // K3: safety inspection + incident (+ completeFollowUp keduanya)
        // dan toolbox meeting dengan ppe_check_notes tercatat.
        $inspection = app(SafetyInspectionService::class)->create([
            'project_id' => $project->id, 'inspection_date' => '2026-03-10',
            'location' => 'Zona A', 'findings' => 'APD sebagian pekerja tidak lengkap.',
            'follow_up_notes' => 'Ganti APD dan brief ulang.',
        ], $actor);
        $inspectionDone = app(SafetyInspectionService::class)->completeFollowUp($inspection->id, [], $actor);
        $this->assertNotNull($inspectionDone->follow_up_completed_at);
        $this->assertSame($actor->id, $inspectionDone->follow_up_completed_by);
        $this->assertSame('Ganti APD dan brief ulang.', $inspectionDone->follow_up_notes);

        $incident = app(IncidentService::class)->create([
            'project_id' => $project->id, 'incident_date' => '2026-03-10',
            'incident_type' => 'Cedera ringan', 'severity' => 'Ringan',
            'description' => 'Pekerja tergelincir di area basah.',
        ], $actor);
        $incidentDone = app(IncidentService::class)->completeFollowUp($incident->id, [
            'follow_up_notes' => 'Area dipasangi rambu licin.',
        ], $actor);
        $this->assertNotNull($incidentDone->follow_up_completed_at);
        $this->assertSame($actor->id, $incidentDone->follow_up_completed_by);
        $this->assertSame('Area dipasangi rambu licin.', $incidentDone->follow_up_notes);

        $meeting = app(ToolboxMeetingService::class)->create([
            'project_id' => $project->id, 'meeting_date' => '2026-03-10',
            'topic' => 'Keselamatan galian dan APD',
            'ppe_check_notes' => 'Semua kru helm dan sepatu lengkap; 1 rompi diganti.',
            'attendees_notes' => 'Kru bekisting 8 orang + subkon galian.',
        ], $actor);
        $this->assertSame($actor->id, $meeting->led_by);
        $this->assertSame('2026-03-10', $meeting->meeting_date->toDateString());

        $this->assertSame(1, SafetyInspection::query()->where('project_id', $project->id)->count());
        $this->assertSame(1, Incident::query()->where('project_id', $project->id)->count());
        $this->assertSame(1, ToolboxMeeting::query()->where('project_id', $project->id)->count());
        $this->assertStringContainsString('rompi', $meeting->ppe_check_notes);

        // SDM: worker Present 3 hari + Absent 1 hari, subkon kru 2 hari.
        // Attendance berdiri sendiri (C-6): tidak menulis manpower.
        $attendance = app(AttendanceService::class);
        foreach (['2026-03-10', '2026-03-11', '2026-03-12'] as $date) {
            $attendance->create([
                'project_id' => $project->id, 'work_date' => $date,
                'status' => 'Present', 'worker_id' => $worker->id,
            ], $actor);
        }
        $attendance->create([
            'project_id' => $project->id, 'work_date' => '2026-03-13',
            'status' => 'Absent', 'worker_id' => $worker->id,
        ], $actor);
        foreach (['2026-03-10', '2026-03-11'] as $date) {
            $attendance->create([
                'project_id' => $project->id, 'work_date' => $date,
                'status' => 'Present', 'subcontractor_id' => $subcontractor->id,
                'headcount' => 6, 'trade' => 'Galian',
            ], $actor);
        }
        $this->assertSame(3, Attendance::query()
            ->where('worker_id', $worker->id)->where('status', 'Present')->count());
        $this->assertSame(1, Attendance::query()
            ->where('worker_id', $worker->id)->where('status', 'Absent')->count());
        $this->assertSame(2, Attendance::query()->where('subcontractor_id', $subcontractor->id)->count());
        $this->assertSame(0, ManpowerEntry::query()->count());

        // Payroll manual (C-7): worker Rp1.500.000,00 dan subkon
        // Rp2.750.000,25. Payroll pertama proyek contoh berurutan
        // pada bucket-nya sendiri (terpisah dari NCR Task 9 test 1).
        $payroll = app(PayrollEntryService::class);
        $workerPayroll = $payroll->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1500000', 'worker_id' => $worker->id,
        ], $actor);
        $subPayroll = $payroll->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '2750000.25', 'subcontractor_id' => $subcontractor->id,
        ], $actor);
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000001', $workerPayroll->number);
        $this->assertSame('KNS-JKT-PRJ001-PAYROLL-2026-000002', $subPayroll->number);

        // Rekap per orang dengan bcadd sama dengan literal fixture —
        // jumlah manual apa adanya, tidak dihitung dari absensi.
        $workerTotal = '0.00';
        foreach (PayrollEntry::query()->where('worker_id', $worker->id)->pluck('amount') as $amount) {
            $workerTotal = bcadd($workerTotal, (string) $amount, 2);
        }
        $subTotal = '0.00';
        foreach (PayrollEntry::query()->where('subcontractor_id', $subcontractor->id)->pluck('amount') as $amount) {
            $subTotal = bcadd($subTotal, (string) $amount, 2);
        }
        $this->assertSame('1500000.00', $workerTotal);
        $this->assertSame('2750000.25', $subTotal);
        $this->assertSame($project->currency_code, $workerPayroll->currency_code);
        $this->assertSame($project->currency_code, $subPayroll->currency_code);
    }

    public function test_tahap6_unflagged_item_opname_flows_without_quality_records(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);

        // Negasi kriteria: item tanpa flag lolos submit+final tanpa
        // inspeksi/lab/NCR apa pun.
        $item = $this->rabItem($company, $branch, $project, qc: false, lab: false);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, '2026-03-05');
        $period = $this->groupWith($entry, '2026-03-01', '2026-03-31', $actor);

        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);
        app(ApprovalService::class)->approve($request->id, $checker->id);

        $this->assertSame('Approved', $period->fresh()->status);
        $this->assertSame('Approved', $entry->fresh()->status);
        $this->assertSame(0, QualityInspection::query()->where('rab_item_id', $item->id)->count());
        $this->assertSame(0, LabTest::query()->where('rab_item_id', $item->id)->count());
        $this->assertSame(0, NonConformance::query()->where('rab_item_id', $item->id)->count());
    }

    public function test_tahap6_rejected_inspection_and_failed_lab_block_final_approval(): void
    {
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company);
        $this->periodRow($company, $branch, $project, 3);
        $this->periodRow($company, $branch, $project, 4);

        // Cabang inspeksi: Rejected lahir sesudah submit memblokir
        // final dengan QUALITY_INSPECTION_REJECTED.
        [$qcPeriod, $qcEntry, $qcRequest] = $this->submittedFlaggedGroup(
            $company, $branch, $project, $actor,
            '2026-03-05', '2026-03-01', '2026-03-31', '2026-03-10', '2026-03-08', '2026-03-12',
        );
        $this->recordInspection($qcEntry->rabItem, $actor, 'Rejected', '2026-03-15', false);
        $this->assertFinalBlocked($qcPeriod, $qcEntry, $qcRequest, $checker, 'QUALITY_INSPECTION_REJECTED');

        // Cabang lab: Fail lahir sesudah submit memblokir final
        // dengan LAB_TEST_FAILED.
        [$labPeriod, $labEntry, $labRequest] = $this->submittedFlaggedGroup(
            $company, $branch, $project, $actor,
            '2026-04-05', '2026-04-01', '2026-04-30', '2026-04-10', '2026-04-08', '2026-04-12',
        );
        $this->recordLab($labEntry->rabItem, $actor, 'Fail', '2026-04-09', '2026-04-14', false);
        $this->assertFinalBlocked($labPeriod, $labEntry, $labRequest, $checker, 'LAB_TEST_FAILED');
    }

    public function test_tahap6_closed_project_and_closed_period_reject_new_records(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $actor->givePermissionTo([
            'quality.inspections.view', 'quality.lab-tests.view', 'fieldhr.payroll-entries.view',
        ]);
        $period = $this->periodRow($company, $branch, $project, 3);
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        // Record lama lahir selagi proyek/periode Open.
        $oldInspection = app(QualityInspectionService::class)->create([
            'rab_item_id' => $item->id, 'inspection_type' => 'RFI', 'inspection_date' => '2026-03-10',
        ], $actor);
        $oldLab = app(LabTestService::class)->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete', 'sample_date' => '2026-03-08',
        ], $actor);
        $oldPayroll = app(PayrollEntryService::class)->create([
            'project_id' => $project->id,
            'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'amount' => '1000000', 'worker_id' => $worker->id,
        ], $actor);

        // Periode Closed: recordResult lab pada test_date periode
        // Closed -> PERIOD_CLOSED, lab tetap Draft tanpa hasil.
        $period->forceFill(['status' => ProjectPeriod::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(
            fn () => app(LabTestService::class)->recordResult($oldLab->id, [
                'test_date' => '2026-03-15', 'result_value' => '28.5',
                'result_unit' => 'MPa', 'result_status' => 'Pass',
            ], $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame('Draft', $oldLab->fresh()->status);
        $this->assertNull($oldLab->fresh()->result_status);

        // Proyek Closed: create inspeksi & payroll baru ditolak
        // PROJECT_CLOSED sebelum record lahir.
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();
        $this->assertDomainCode(
            fn () => app(QualityInspectionService::class)->create([
                'rab_item_id' => $item->id, 'inspection_type' => 'RFI', 'inspection_date' => '2026-03-11',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertDomainCode(
            fn () => app(PayrollEntryService::class)->create([
                'project_id' => $project->id,
                'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
                'amount' => '1000000', 'worker_id' => $worker->id,
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(1, QualityInspection::query()->count());
        $this->assertSame(1, PayrollEntry::query()->count());

        // Bacaan record lama tetap boleh (view lenient pada proyek
        // Closed) dan isinya utuh.
        $this->assertTrue(app(QualityInspectionPolicy::class)->view($actor, $oldInspection->fresh()));
        $this->assertTrue(app(LabTestPolicy::class)->view($actor, $oldLab->fresh()));
        $this->assertTrue(app(PayrollEntryPolicy::class)->view($actor, $oldPayroll->fresh()));
        $this->assertSame('Draft', $oldInspection->fresh()->status);
        $this->assertSame('1000000.00', $oldPayroll->fresh()->amount);
    }

    private function assertFinalBlocked(
        OpnamePeriod $period,
        ProgressEntry $entry,
        ApprovalRequest $request,
        User $checker,
        string $code,
    ): void {
        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, $checker->id),
            $code,
        );
        $this->assertSame('Submitted', $period->fresh()->status);
        $this->assertSame('Submitted', $entry->fresh()->status);
        $this->assertNull($entry->fresh()->verified_by);
        $this->assertNull($entry->fresh()->cumulative_volume);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
    }

    /**
     * @return array{OpnamePeriod, ProgressEntry, ApprovalRequest}
     */
    private function submittedFlaggedGroup(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        string $entryDate,
        string $periodStart,
        string $periodEnd,
        string $inspectionDate,
        string $sampleDate,
        string $testDate,
    ): array {
        $item = $this->rabItem($company, $branch, $project, qc: true, lab: true);
        $entry = $this->recordEntry($company, $branch, $project, $actor, $item, $entryDate);
        $this->recordInspection($item, $actor, 'Accepted', $inspectionDate, true);
        $this->recordLab($item, $actor, 'Pass', $sampleDate, $testDate, true);
        $period = $this->groupWith($entry, $periodStart, $periodEnd, $actor);
        $request = app(OpnamePeriodService::class)->submitForApproval($period->id, $actor);

        return [$period, $entry, $request];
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

    /**
     * @return array{Company, Branch, Project, User, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Project Manager');

        return [$company, $branch, $project, $actor, $checker];
    }

    private function rabItem(Company $company, Branch $branch, Project $project, bool $qc, bool $lab): RabItem
    {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000',
            'requires_qc_inspection' => $qc,
            'requires_lab_test' => $lab,
        ]);
    }

    private function recordEntry(
        Company $company,
        Branch $branch,
        Project $project,
        User $actor,
        RabItem $item,
        string $progressDate,
    ): ProgressEntry {
        $report = DailyReport::query()
            ->where('project_id', $project->id)
            ->whereDate('report_date', $progressDate)
            ->first()
            ?? DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'project_id' => $project->id, 'reported_by' => $actor->id,
                'report_date' => $progressDate, 'status' => DailyReport::STATUS_SUBMITTED,
            ]);

        $entry = ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'daily_report_id' => $report->id,
            'rab_item_id' => $item->id, 'measured_by' => $actor->id,
            'status' => ProgressEntry::STATUS_DRAFT, 'period_volume' => '10.0000',
            'progress_date' => $progressDate, 'opname_period_id' => null,
        ]);
        foreach (['backup_quantity', 'photo_during', 'photo_after', 'photo_before'] as $type) {
            $this->factoryAttachment($entry, $type, $actor);
        }

        return $entry;
    }

    private function factoryAttachment(ProgressEntry $entry, string $type, User $actor): DocumentAttachment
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
            'type' => $type, 'status' => DocumentAttachment::STATUS_SUBMITTED,
            'uploaded_by' => $actor->id, 'revision_number' => $revisionNumber,
        ]);
    }

    private function groupWith(ProgressEntry $first, string $start, string $end, User $actor): OpnamePeriod
    {
        $service = app(OpnamePeriodService::class);
        $period = $service->create([
            'project_id' => (int) $first->project_id, 'period_type' => 'Monthly',
            'period_start' => $start, 'period_end' => $end,
        ], $actor);
        $service->addEntries($period->id, [$first->id], $actor);

        return $period;
    }

    private function recordInspection(
        RabItem $item,
        User $actor,
        string $result,
        string $inspectionDate,
        bool $withEvidence,
    ): QualityInspection {
        $service = app(QualityInspectionService::class);
        $inspection = $service->create([
            'rab_item_id' => $item->id,
            'inspection_type' => 'RFI',
            'inspection_date' => $inspectionDate,
        ], $actor);

        if ($withEvidence) {
            $service->attachEvidence(
                $inspection->id, 'signed_minutes', UploadedFile::fake()->create('ba.pdf'), $actor,
            );
        }

        $service->recordResult($inspection->id, ['result' => $result], $actor);

        return $inspection->fresh();
    }

    private function recordLab(
        RabItem $item,
        User $actor,
        string $status,
        string $sampleDate,
        string $testDate,
        bool $withEvidence,
    ): LabTest {
        $service = app(LabTestService::class);
        $lab = $service->create([
            'rab_item_id' => $item->id, 'test_type' => 'Concrete',
            'sample_date' => $sampleDate,
        ], $actor);

        if ($withEvidence) {
            $service->attachResult($lab->id, UploadedFile::fake()->create('lab.pdf'), $actor);
        }

        $service->recordResult($lab->id, [
            'test_date' => $testDate, 'result_value' => '28.5',
            'result_unit' => 'MPa', 'result_status' => $status,
        ], $actor);

        return $lab->fresh();
    }

    private function openNcr(RabItem $item, User $actor, string $reportedDate): NonConformance
    {
        return app(NonConformanceService::class)->create([
            'rab_item_id' => $item->id,
            'reported_date' => $reportedDate,
            'description' => 'Ketidaksesuaian mutu.',
        ], $actor);
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);
    }

    private function seedApprovalChain(Company $company): void
    {
        app(ApprovalConfigService::class)->seedDefault('opname_period', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
    }
}

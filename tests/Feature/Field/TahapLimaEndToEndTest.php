<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Services\DocumentTransmittalService;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\ShopDrawingService;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\OpnamePeriodService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Field\Services\ProgressEvidenceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 5 (spec §12) pada proyek contoh:
 * laporan lapangan dibuat lewat payload offline (POST
 * /field-sync/batch sebagai simulasi offline per batas bukti plan
 * — kontrak HTTP/service, bukan runtime browser IndexedDB/SW),
 * tersinkron tanpa dobel (replay client_uuid yang sama), dan
 * opname tanpa foto during/after — atau entry pertama tanpa foto
 * before — tidak dapat di-approve (gate Task 3–5), ditambah
 * penutup tahap: manpower/equipment lewat jalur sinkron tetap
 * proyek Closed menolak sinkron & create online, periode ditutup
 * antara sinkron dan submit opname menggagalkan submit, aktor
 * luar scope menjadi konflik tanpa data baru, dan gerbang SEND
 * transmittal (Task 8) pada foto hasil sinkron.
 */
class TahapLimaEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_tahap5_criteria_offline_sync_to_approved_opname_without_duplicate(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $this->seedApprovalChain($company, 'opname_period');
        $this->seedApprovalChain($company, 'shop_drawing');

        // Satu RabRevision Approved dengan dua item: biasa dan
        // berflag shop drawing.
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);
        $plainItem = $this->rabItem($company, $branch, $project, $revision, false);
        $flaggedItem = $this->rabItem($company, $branch, $project, $revision, true);

        // Shop drawing item berflag di-approve lewat jalur nyata
        // (submitForApproval + ApprovalService) sebelum sinkron —
        // detektor sinkron Task 6 menolak item berflag tanpa
        // drawing Approved pada titik itu juga.
        $drawing = app(ShopDrawingService::class)->submitForApproval(
            $flaggedItem->id,
            UploadedFile::fake()->create('gambar.pdf', 120, 'application/pdf'),
            $actor,
        );
        $drawingRequest = ApprovalRequest::query()
            ->where('subject_type', DocumentAttachment::class)
            ->where('subject_id', $drawing->id)
            ->where('subject_key', 'shop_drawing')
            ->sole();
        app(ApprovalService::class)->approve($drawingRequest->id, $checker->id);
        $this->assertSame('Approved', $drawing->fresh()->status);
        $this->assertTrue(app(ShopDrawingService::class)->gateAllowsWork($flaggedItem->id));

        // Manpower & equipment harian ikut payload offline yang
        // sama (penutup Step 4 brief: bukti tahap mencakup
        // keduanya lewat jalur sinkron Task 6).
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $reportUuid = (string) Str::uuid();
        $plainEntryUuid = (string) Str::uuid();
        $flaggedEntryUuid = (string) Str::uuid();
        $payload = fn (): array => [
            'client_uuid' => $reportUuid,
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'weather' => 'Cerah',
            'manpower_entries' => [[
                'worker_id' => $worker->id, 'headcount' => 1, 'trade' => 'Tukang', 'notes' => null,
            ]],
            'equipment_entries' => [[
                'equipment_id' => $equipment->id, 'operating_hours' => '7.50', 'notes' => null,
            ]],
            'progress_entries' => [
                $this->syncEntryPayload($plainItem, $plainEntryUuid, '2026-03-05', '25.0000'),
                $this->syncEntryPayload($flaggedItem, $flaggedEntryUuid, '2026-03-05', '40.0000'),
            ],
        ];

        // (1) Payload offline: laporan + dua entry lengkap
        // (backup+before+during+after) tersinkron sebagai Draft
        // dengan foto Submitted; tidak ada approval apa pun.
        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$payload()]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'created');

        $report = DailyReport::query()->where('client_uuid', $reportUuid)->sole();
        $plainEntry = ProgressEntry::query()->where('client_uuid', $plainEntryUuid)->sole();
        $flaggedEntry = ProgressEntry::query()->where('client_uuid', $flaggedEntryUuid)->sole();
        $this->assertSame(DailyReport::STATUS_DRAFT, $report->status);
        $this->assertSame('Cerah', $report->weather);
        $this->assertSame(1, $report->manpowerEntries()->count());
        $this->assertSame($worker->id, (int) $report->manpowerEntries()->sole()->worker_id);
        $this->assertSame(1, $report->equipmentEntries()->count());
        $this->assertSame('7.50', (string) $report->equipmentEntries()->sole()->operating_hours);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $plainEntry->status);
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $flaggedEntry->status);
        foreach ([$plainEntry, $flaggedEntry] as $entry) {
            $this->assertSame(
                ['Submitted'],
                $entry->attachments()->pluck('status')->unique()->values()->all(),
            );
            $this->assertSame(4, $entry->attachments()->count());
        }
        $filesAfterCreate = collect(Storage::disk('s3')->allFiles())->sort()->values()->all();

        // (2) Replay payload yang sama: replayed, tepat satu baris
        // per client_uuid, tanpa objek berkas baru.
        $this->post('/field-sync/batch', ['items' => [$payload()]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'replayed')
            ->assertJsonPath('results.0.daily_report_id', $report->id);
        $this->assertSame(1, DailyReport::query()->where('client_uuid', $reportUuid)->count());
        $this->assertSame(1, ProgressEntry::query()->where('client_uuid', $plainEntryUuid)->count());
        $this->assertSame(1, ProgressEntry::query()->where('client_uuid', $flaggedEntryUuid)->count());
        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame(2, ProgressEntry::query()->count());
        $this->assertSame(8, DocumentAttachment::query()
            ->where('attachable_type', ProgressEntry::class)->count());
        $this->assertSame($filesAfterCreate, collect(Storage::disk('s3')->allFiles())->sort()->values()->all());
        $this->assertSame(1, $report->fresh()->manpowerEntries()->count());
        $this->assertSame(1, $report->fresh()->equipmentEntries()->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());

        // (3) Submit laporan, kelompokkan mingguan, ajukan, checker
        // approve via ApprovalService.
        app(DailyReportService::class)->submit($report->id, $actor);
        $opnameService = app(OpnamePeriodService::class);
        $period = $opnameService->create([
            'project_id' => $project->id, 'period_type' => 'Weekly',
            'period_start' => '2026-03-01', 'period_end' => '2026-03-07',
        ], $actor);
        $opnameService->addEntries($period->id, [$plainEntry->id, $flaggedEntry->id], $actor);
        $request = $opnameService->submitForApproval($period->id, $actor);
        $this->assertSame('opname_period', $request->subject_key);
        app(ApprovalService::class)->approve($request->id, $checker->id);

        // (4) Finalisasi: entry Approved + verified_by checker +
        // snapshot kumulatif per item, foto before/during/after
        // Approved, backup tetap Submitted, laporan Locked, dan
        // % fisik = cumulative/volume (bcmath, skala plan).
        $this->assertSame(OpnamePeriod::STATUS_APPROVED, $period->fresh()->status);
        $this->assertSame($checker->id, (int) $period->fresh()->approved_by);

        $expected = [
            [(int) $plainEntry->id, '25.0000', '100.0000'],
            [(int) $flaggedEntry->id, '40.0000', '100.0000'],
        ];
        foreach ($expected as [$entryId, $cumulative, $volume]) {
            $freshEntry = ProgressEntry::with('rabItem')->findOrFail($entryId);
            $this->assertSame(ProgressEntry::STATUS_APPROVED, $freshEntry->status);
            $this->assertSame($checker->id, $freshEntry->verified_by);
            $this->assertSame($cumulative, $freshEntry->cumulative_volume);
            $this->assertSame('Approved', $freshEntry->attachments()->where('type', 'photo_before')->sole()->status);
            $this->assertSame('Approved', $freshEntry->attachments()->where('type', 'photo_during')->sole()->status);
            $this->assertSame('Approved', $freshEntry->attachments()->where('type', 'photo_after')->sole()->status);
            $this->assertSame('Submitted', $freshEntry->attachments()->where('type', 'backup_quantity')->sole()->status);

            $expectedPercent = bcmul(bcdiv($cumulative, $volume, 6), '100', 4);
            $this->assertSame($expectedPercent, app(ProgressEntryService::class)->physicalPercent((int) $freshEntry->rab_item_id));
            $this->assertSame($cumulative, app(ProgressEntryService::class)->cumulativeApprovedVolume((int) $freshEntry->rab_item_id));
        }
        $this->assertSame('25.0000', app(ProgressEntryService::class)->physicalPercent($plainItem->id));
        $this->assertSame('40.0000', app(ProgressEntryService::class)->physicalPercent($flaggedItem->id));
        $this->assertSame(DailyReport::STATUS_LOCKED, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->locked_at);

        // Rantai bukti satu entry Approved tertelusur utuh:
        // entry → RabItem → RabRevision → attachments per tipe.
        $traced = $plainEntry->fresh();
        $this->assertSame($plainItem->id, (int) $traced->rab_item_id);
        $this->assertSame($plainItem->id, (int) $traced->rabItem->id);
        $this->assertSame($revision->id, (int) $traced->rabItem->rabRevision->id);
        $this->assertSame(RabRevision::STATUS_APPROVED, $traced->rabItem->rabRevision->status);
        $this->assertSame($project->id, (int) $traced->rabItem->rabRevision->project_id);
        // Pemeriksaan shop drawing kedua (finalisasi Task 5)
        // terbukti oleh keberhasilan approve di atas; drawing
        // tetap Approved dan gate tetap lolos sesudahnya.
        $this->assertSame('Approved', $drawing->fresh()->status);
        $this->assertTrue(app(ShopDrawingService::class)->gateAllowsWork($flaggedItem->id));
        foreach ($traced->attachments()->get() as $attachment) {
            Storage::disk('s3')->assertExists($attachment->file_path);
        }
        $attachmentStatuses = $traced->attachments()->pluck('status', 'type')->all();
        ksort($attachmentStatuses);
        $this->assertSame(
            [
                'backup_quantity' => 'Submitted',
                'photo_after' => 'Approved',
                'photo_before' => 'Approved',
                'photo_during' => 'Approved',
            ],
            $attachmentStatuses,
        );
    }

    public function test_opname_without_during_after_or_first_before_cannot_be_approved(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $this->seedApprovalChain($company, 'opname_period');

        // (a) Entry tanpa foto after: submitForApproval melempar
        // PROGRESS_PHOTO_AFTER_REQUIRED; approve tidak pernah
        // tercapai (tanpa ApprovalRequest sama sekali).
        $itemA = $this->rabItem($company, $branch, $project);
        [,$entryA] = $this->onlineEntry(
            $project, $actor, $itemA, '2026-03-05', '2026-03-05', '10.0000',
            ['backup_quantity', 'photo_before', 'photo_during'],
        );
        $periodA = $this->groupedWeekly($project, $actor, '2026-03-01', '2026-03-07', $entryA);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodA->id, $actor),
            'PROGRESS_PHOTO_AFTER_REQUIRED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryA->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $periodA->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)->where('subject_id', $periodA->id)->count());

        // (b) Entry pertama tanpa foto before (backup+during+after
        // lengkap): PROGRESS_PHOTO_BEFORE_REQUIRED pada submit.
        $itemB = $this->rabItem($company, $branch, $project);
        [,$entryB] = $this->onlineEntry(
            $project, $actor, $itemB, '2026-03-09', '2026-03-09', '10.0000',
            ['backup_quantity', 'photo_during', 'photo_after'],
        );
        $periodB = $this->groupedWeekly($project, $actor, '2026-03-08', '2026-03-14', $entryB);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($periodB->id, $actor),
            'PROGRESS_PHOTO_BEFORE_REQUIRED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entryB->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $periodB->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)->where('subject_id', $periodB->id)->count());

        // (c) Entry pertama item sama dengan before berhasil
        // di-approve lebih dulu...
        $itemC = $this->rabItem($company, $branch, $project);
        [,$entryC1] = $this->onlineEntry(
            $project, $actor, $itemC, '2026-03-16', '2026-03-16', '10.0000',
            ['backup_quantity', 'photo_before', 'photo_during', 'photo_after'],
        );
        $periodC1 = $this->groupedWeekly($project, $actor, '2026-03-15', '2026-03-21', $entryC1);
        $requestC1 = app(OpnamePeriodService::class)->submitForApproval($periodC1->id, $actor);
        app(ApprovalService::class)->approve($requestC1->id, $checker->id);
        $this->assertSame(ProgressEntry::STATUS_APPROVED, $entryC1->fresh()->status);
        $this->assertSame('10.0000', $entryC1->fresh()->cumulative_volume);

        // ...sehingga entry kedua item yang sama tanpa before
        // bebas kewajiban before: submit+approve berhasil dan
        // kumulatif menumpuk di atas entry pertama.
        [,$entryC2] = $this->onlineEntry(
            $project, $actor, $itemC, '2026-03-23', '2026-03-23', '10.0000',
            ['backup_quantity', 'photo_during', 'photo_after'],
        );
        $periodC2 = $this->groupedWeekly($project, $actor, '2026-03-22', '2026-03-28', $entryC2);
        $requestC2 = app(OpnamePeriodService::class)->submitForApproval($periodC2->id, $actor);
        app(ApprovalService::class)->approve($requestC2->id, $checker->id);

        $freshC2 = $entryC2->fresh();
        $this->assertSame(ProgressEntry::STATUS_APPROVED, $freshC2->status);
        $this->assertSame($checker->id, $freshC2->verified_by);
        $this->assertSame('20.0000', $freshC2->cumulative_volume);
        $this->assertSame(0, $freshC2->attachments()->where('type', 'photo_before')->count());
        $this->assertSame('Approved', $freshC2->attachments()->where('type', 'photo_during')->sole()->status);
        $this->assertSame('Approved', $freshC2->attachments()->where('type', 'photo_after')->sole()->status);
        $this->assertSame('Submitted', $freshC2->attachments()->where('type', 'backup_quantity')->sole()->status);
    }

    public function test_tahap5_closed_project_and_period_and_scope_gates(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->seedApprovalChain($company, 'opname_period');

        // (1) Proyek Closed menolak sinkron sebagai konflik
        // PROJECT_CLOSED, tanpa data dan tanpa berkas.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJCL1', 'status' => Project::STATUS_CLOSED,
        ]);
        $closedItem = $this->rabItem($company, $branch, $closedProject);
        $this->periodRow($company, $branch, $closedProject, 3, ProjectPeriod::STATUS_OPEN);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [[
            'client_uuid' => (string) Str::uuid(),
            'project_id' => $closedProject->id,
            'report_date' => '2026-03-05',
            'progress_entries' => [
                $this->syncEntryPayload($closedItem, (string) Str::uuid(), '2026-03-05', '10.0000'),
            ],
        ]]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PROJECT_CLOSED');
        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(0, ProgressEntry::query()->count());
        $this->assertSame('PROJECT_CLOSED', FieldSyncConflict::sole()->reason_code);
        $this->assertSame([], Storage::disk('s3')->allFiles());

        // (2) Proyek Closed juga menolak create online.
        $this->assertDomainCode(
            fn () => app(DailyReportService::class)->create([
                'project_id' => $closedProject->id, 'report_date' => '2026-03-05',
            ], $actor),
            'PROJECT_CLOSED',
        );
        $this->assertSame(0, DailyReport::query()->count());

        // (3) Periode ditutup antara sinkron dan submit opname:
        // sinkron + submit laporan berhasil selagi periode Open,
        // lalu submit kelompok ditolak PERIOD_CLOSED.
        $marchRow = $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();
        $this->post('/field-sync/batch', ['items' => [[
            'client_uuid' => $reportUuid,
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'progress_entries' => [
                $this->syncEntryPayload($item, $entryUuid, '2026-03-05', '10.0000'),
            ],
        ]]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'created');

        $report = DailyReport::query()->where('client_uuid', $reportUuid)->sole();
        $entry = ProgressEntry::query()->where('client_uuid', $entryUuid)->sole();
        app(DailyReportService::class)->submit($report->id, $actor);
        $period = $this->groupedWeekly($project, $actor, '2026-03-01', '2026-03-07', $entry);

        app(PeriodLockService::class)->lock($marchRow->id, $actor->id);
        $this->assertDomainCode(
            fn () => app(OpnamePeriodService::class)->submitForApproval($period->id, $actor),
            'PERIOD_CLOSED',
        );
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $entry->fresh()->status);
        $this->assertSame(OpnamePeriod::STATUS_DRAFT, $period->fresh()->status);
        $this->assertSame(0, ApprovalRequest::query()
            ->where('subject_type', OpnamePeriod::class)->where('subject_id', $period->id)->count());

        // (4) Aktor luar scope: konflik AUTHORIZATION_FAILED per
        // item, nol data baru, dan data hasil sinkron sah tidak
        // tertimpa/terubah oleh percobaan itu.
        $filesBefore = collect(Storage::disk('s3')->allFiles())->sort()->values()->all();
        $foreignCompany = Company::factory()->create(['code' => 'FRN']);
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id, 'code' => 'SBY']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $foreignBranch->id]);
        $foreignActor->givePermissionTo(['field.daily-reports.create', 'field.progress-entries.create']);
        $this->useCompanyContext($foreignActor);
        $this->actingAs($foreignActor);
        $this->post('/field-sync/batch', ['items' => [[
            'client_uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'progress_entries' => [
                $this->syncEntryPayload($item, (string) Str::uuid(), '2026-03-05', '10.0000'),
            ],
        ]]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'AUTHORIZATION_FAILED');

        $this->useCompanyContext($actor);
        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame(1, ProgressEntry::query()->count());
        $freshEntry = $entry->fresh();
        $this->assertSame(ProgressEntry::STATUS_DRAFT, $freshEntry->status);
        $this->assertSame('10.0000', (string) $freshEntry->period_volume);
        $this->assertSame(4, $freshEntry->attachments()->count());
        $this->assertSame(
            ['Submitted'],
            $freshEntry->attachments()->pluck('status')->unique()->values()->all(),
        );
        $this->assertSame($filesBefore, collect(Storage::disk('s3')->allFiles())->sort()->values()->all());
        $foreignConflict = FieldSyncConflict::query()
            ->where('reason_code', 'AUTHORIZATION_FAILED')->sole();
        $this->assertSame($foreignCompany->id, (int) $foreignConflict->company_id);
    }

    public function test_tahap5_transmittal_send_gate_end_to_end(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor, $checker] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);

        // Foto hasil sinkron berstatus Submitted (jalur Task 6
        // nyata, bukan factory attachment).
        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [[
            'client_uuid' => (string) Str::uuid(),
            'project_id' => $project->id,
            'report_date' => '2026-03-05',
            'progress_entries' => [
                $this->syncEntryPayload($item, (string) Str::uuid(), '2026-03-05', '10.0000'),
            ],
        ]]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'created');

        $syncedPhoto = ProgressEntry::sole()->attachments()
            ->where('type', 'photo_during')->sole();
        $this->assertSame(DocumentAttachment::STATUS_SUBMITTED, $syncedPhoto->status);

        $transmittals = app(DocumentTransmittalService::class);

        // Foto Submitted boleh menjadi baris transmittal dan
        // SEND berhasil (gerbang Task 8 menerima Submitted).
        $sentTransmittal = $transmittals->create([
            'project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner',
        ], $actor);
        $transmittals->addLine($sentTransmittal->id, $syncedPhoto->id, $actor);
        $transmittals->send($sentTransmittal->id, $actor);
        $this->assertSame('Sent', $sentTransmittal->fresh()->status);
        $this->assertNotNull($sentTransmittal->fresh()->sent_at);

        // Attachment Draft pada transmittal lain tetap boleh
        // dirakit sebagai baris (assembly), tetapi SEND ditolak
        // TRANSMITTAL_ATTACHMENT_NOT_USABLE dan transmittal utuh
        // Draft tanpa audit sent. Attachment Draft adalah
        // fixture factory mengikuti preseden Task 8
        // (DocumentTransmittalTest): tidak ada jalur service
        // publik yang menghasilkan Draft tanpa submit.
        $draftAttachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => DocumentAttachment::STATUS_DRAFT, 'register_number' => 'REG-T5-GATE-1',
        ]);
        $draftTransmittal = $transmittals->create([
            'project_id' => $project->id, 'sender_name' => 'Kontraktor', 'recipient_name' => 'Owner',
        ], $actor);
        $transmittals->addLine($draftTransmittal->id, $draftAttachment->id, $actor);
        $this->assertSame('Draft', $draftTransmittal->fresh()->status);
        $this->assertSame(1, $draftTransmittal->fresh()->lines()->count());

        $this->assertDomainCode(
            fn () => $transmittals->send($draftTransmittal->id, $actor),
            'TRANSMITTAL_ATTACHMENT_NOT_USABLE',
        );
        $this->assertSame('Draft', $draftTransmittal->fresh()->status);
        $this->assertNull($draftTransmittal->fresh()->sent_at);
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', DocumentTransmittal::class)
            ->where('auditable_id', $draftTransmittal->id)
            ->where('event', 'sent')
            ->count());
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
        $actor->givePermissionTo([
            'field.daily-reports.view', 'field.daily-reports.create', 'field.daily-reports.update',
            'field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update',
            'field.sync-conflicts.view', 'field.sync-conflicts.update',
            'approvals.requests.submit',
        ]);
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Project Manager');

        return [$company, $branch, $project, $actor, $checker];
    }

    private function seedApprovalChain(Company $company, string $subjectKey): void
    {
        app(ApprovalConfigService::class)->seedDefault($subjectKey, $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
    }

    private function periodRow(Company $company, Branch $branch, Project $project, int $month, string $status): ProjectPeriod
    {
        return ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => $month,
            'status' => $status,
        ]);
    }

    private function rabItem(
        Company $company,
        Branch $branch,
        Project $project,
        ?RabRevision $revision = null,
        bool $flagged = false,
    ): RabItem {
        $revision ??= RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => RabRevision::STATUS_APPROVED,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => '100.0000', 'requires_shop_drawing' => $flagged,
        ]);
    }

    /**
     * Satu entry payload sinkron dengan berkas fake BARU pada
     * setiap panggilan (instance UploadedFile tidak dipakai ulang
     * antar-request replay).
     *
     * @return array<string, mixed>
     */
    private function syncEntryPayload(RabItem $item, string $entryUuid, string $date, string $volume): array
    {
        return [
            'client_uuid' => $entryUuid,
            'rab_item_id' => $item->id,
            'progress_date' => $date,
            'period_volume' => $volume,
            'files' => [
                'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf'),
                'photo_before' => UploadedFile::fake()->image('before.jpg'),
                'photo_during' => UploadedFile::fake()->image('during.jpg'),
                'photo_after' => UploadedFile::fake()->image('after.jpg'),
            ],
        ];
    }

    /**
     * Jalur online nyata Task 2 skenario (b): laporan harian +
     * entry dibuat ProgressEntryService, bukti dilampirkan lewat
     * ProgressEvidenceService sesungguhnya pada tipe yang
     * disebut, lalu laporan disubmit — pasangan layak kelompok.
     *
     * @param  list<string>  $evidenceTypes
     * @return array{DailyReport, ProgressEntry}
     */
    private function onlineEntry(
        Project $project,
        User $actor,
        RabItem $item,
        string $reportDate,
        string $progressDate,
        string $volume,
        array $evidenceTypes,
    ): array {
        $report = app(DailyReportService::class)->create([
            'project_id' => $project->id, 'report_date' => $reportDate,
        ], $actor);
        $entry = app(ProgressEntryService::class)->create([
            'daily_report_id' => $report->id, 'rab_item_id' => $item->id,
            'progress_date' => $progressDate, 'period_volume' => $volume,
        ], $actor);

        $evidence = app(ProgressEvidenceService::class);
        foreach ($evidenceTypes as $type) {
            $file = $type === 'backup_quantity'
                ? UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf')
                : UploadedFile::fake()->image($type.'.jpg');
            $evidence->attachEvidence($entry->id, $type, $file, $actor);
        }

        app(DailyReportService::class)->submit($report->id, $actor);

        return [$report, $entry];
    }

    private function groupedWeekly(Project $project, User $actor, string $start, string $end, ProgressEntry $entry): OpnamePeriod
    {
        $service = app(OpnamePeriodService::class);
        $period = $service->create([
            'project_id' => $project->id, 'period_type' => 'Weekly',
            'period_start' => $start, 'period_end' => $end,
        ], $actor);
        $service->addEntries($period->id, [$entry->id], $actor);

        return $period;
    }
}

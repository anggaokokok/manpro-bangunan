<?php

namespace Tests\Feature\Field;

use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Filament\Resources\Pages\ViewFieldSyncConflict;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Field\Services\DailyReportService;
use App\Domains\Field\Services\FieldSyncService;
use App\Domains\Field\Services\ProgressEntryService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class FieldSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_creates_draft_report_entries_and_submitted_photos(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $response = $this->post('/field-sync/batch', [
            'items' => [[
                'client_uuid' => $reportUuid, 'project_id' => $project->id, 'report_date' => '2026-03-05',
                'progress_entries' => [[
                    'client_uuid' => $entryUuid, 'rab_item_id' => $item->id,
                    'progress_date' => '2026-03-05', 'period_volume' => '10.0000',
                    'files' => [
                        'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf'),
                        'photo_during' => UploadedFile::fake()->image('during.jpg'),
                        'photo_after' => UploadedFile::fake()->image('after.jpg'),
                    ],
                ]],
            ]],
        ]);

        $response->assertOk()->assertJsonPath('results.0.status', 'created');
        $report = DailyReport::sole();
        $this->assertSame('Draft', $report->status);
        $this->assertSame($reportUuid, $report->client_uuid);
        $this->assertSame('Draft', ProgressEntry::sole()->status);
        $this->assertSame(
            [$entryUuid => ProgressEntry::sole()->id],
            $response->json('results.0.progress_entry_ids'),
        );
        $this->assertSame($report->id, $response->json('results.0.daily_report_id'));
        $this->assertSame(3, ProgressEntry::sole()->attachments()->where('status', 'Submitted')->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());

        foreach (ProgressEntry::sole()->attachments()->get() as $attachment) {
            Storage::disk('s3')->assertExists($attachment->file_path);
            $this->assertMatchesRegularExpression(
                '#^documents/'.$company->id.'/\d{4}/\d{2}/[0-9a-f-]+\.[a-z0-9]+$#',
                $attachment->file_path,
            );
        }
    }

    public function test_sync_replay_of_same_client_uuid_does_not_duplicate_anything(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        $filesBefore = collect(Storage::disk('s3')->allFiles())->sort()->values()->all();

        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'replayed')
            ->assertJsonPath('results.0.daily_report_id', DailyReport::sole()->id)
            ->assertJsonPath('results.0.progress_entry_ids.'.$entryUuid, ProgressEntry::sole()->id)
            ->assertJsonPath('results.0.reason', null);

        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame(1, ProgressEntry::query()->count());
        $this->assertSame(3, DocumentAttachment::query()->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());
        $this->assertSame($filesBefore, collect(Storage::disk('s3')->allFiles())->sort()->values()->all());
    }

    public function test_sync_into_locked_period_or_superseded_revision_goes_to_conflict_queue(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_CLOSED);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $response = $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PERIOD_CLOSED')
            ->assertJsonPath('results.0.daily_report_id', null);
        $this->assertSame(0, DailyReport::query()->count());

        $conflict = FieldSyncConflict::sole();
        $this->assertSame(FieldSyncConflict::STATUS_OPEN, $conflict->status);
        $this->assertSame('PERIOD_CLOSED', $conflict->reason_code);
        $this->assertSame($reportUuid, $conflict->client_uuid);
        $this->assertSame($actor->id, (int) $conflict->actor_id);
        $this->assertSame([], Storage::disk('s3')->allFiles());

        // Ringkasan payload tanpa isi berkas: nama + tipe + ukuran.
        $payloadJson = json_encode($conflict->payload);
        $this->assertStringContainsString('backup.pdf', $payloadJson);
        $this->assertStringNotContainsString('contents', $payloadJson);
        $this->assertSame('2026-03-05', $conflict->payload['report_date'] ?? null);

        // Sync ulang UUID yang sama: konflik yang sama, tanpa baris kedua.
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()->assertJsonPath('results.0.status', 'conflict');
        $this->assertSame(1, FieldSyncConflict::query()->count());
        $this->assertSame(0, DailyReport::query()->count());

        // Revisi Superseded (periode April Open agar isolasi tercapai).
        $supersededItem = $this->rabItem($company, $branch, $project, revisionStatus: RabRevision::STATUS_SUPERSEDED);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload(
                $project, $supersededItem, (string) Str::uuid(), (string) Str::uuid(), '2026-04-05',
            )],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'RAB_REVISION_NOT_APPROVED');
        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(2, FieldSyncConflict::query()->count());
    }

    public function test_sync_item_failure_does_not_cancel_other_batch_items(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project, volume: '100.0000');

        // Item pertama: dua entry 60 + 60 pada RabItem yang sama
        // melampaui volume intra-payload (ruling K9) -> konflik
        // sebelum create apa pun.
        $conflicting = $this->syncPayload(
            $project, $item, (string) Str::uuid(), (string) Str::uuid(), '2026-03-05', '60.0000',
        );
        $conflicting['progress_entries'][] = [
            'client_uuid' => (string) Str::uuid(), 'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05', 'period_volume' => '60.0000',
            'files' => ['photo_during' => UploadedFile::fake()->image('during-2.jpg')],
        ];
        $valid = $this->syncPayload(
            $project, $item, (string) Str::uuid(), (string) Str::uuid(), '2026-03-06', '10.0000',
        );

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$conflicting, $valid]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PROGRESS_VOLUME_EXCEEDED')
            ->assertJsonPath('results.1.status', 'created');

        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame('2026-03-06', DailyReport::sole()->report_date->format('Y-m-d'));
        $this->assertSame(1, ProgressEntry::query()->count());
        $this->assertSame(1, FieldSyncConflict::query()->count());
        $this->assertSame('PROGRESS_VOLUME_EXCEEDED', FieldSyncConflict::sole()->reason_code);
    }

    public function test_sync_never_approves_anything(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, (string) Str::uuid(), (string) Str::uuid())],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        $this->assertSame('Draft', DailyReport::sole()->status);
        $this->assertSame('Draft', ProgressEntry::sole()->status);
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertSame(
            ['Submitted'],
            ProgressEntry::sole()->attachments()->pluck('status')->unique()->values()->all(),
        );
        $this->assertNull(ProgressEntry::sole()->submitted_at);
        $this->assertNull(DailyReport::sole()->submitted_at);
    }

    public function test_sync_rejects_unauthenticated_and_underprivileged_actors(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $payload = ['items' => [$this->syncPayload($project, $item, (string) Str::uuid(), (string) Str::uuid())]];

        // Tanpa login: redirect ke login panel (Filament Authenticate).
        $guest = $this->post('/field-sync/batch', $payload);
        $guest->assertStatus(302);
        $this->assertStringContainsString('/admin/login', (string) $guest->headers->get('Location'));
        $this->assertSame(0, DailyReport::query()->count());

        // Kurang satu permission: 403 sebelum pemrosesan batch.
        $underprivileged = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $underprivileged->givePermissionTo(['field.progress-entries.create']);
        $this->actingAs($underprivileged);
        $this->post('/field-sync/batch', $payload)->assertForbidden();
        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());

        // Aktor luar scope (company lain): konflik AUTHORIZATION_FAILED
        // per item, tanpa data dan tanpa kegagalan HTTP batch.
        $foreignCompany = Company::factory()->create(['code' => 'FRN']);
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id, 'code' => 'SBY']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $foreignBranch->id]);
        $foreignActor->givePermissionTo(['field.daily-reports.create', 'field.progress-entries.create']);
        $this->actingAs($foreignActor);
        $this->post('/field-sync/batch', $payload)
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'AUTHORIZATION_FAILED');
        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(1, FieldSyncConflict::query()->count());
        $this->assertSame('AUTHORIZATION_FAILED', FieldSyncConflict::sole()->reason_code);
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_resolve_conflict_only_marks_resolved(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_CLOSED);
        $item = $this->rabItem($company, $branch, $project);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, (string) Str::uuid(), (string) Str::uuid())],
        ])->assertOk()->assertJsonPath('results.0.status', 'conflict');
        $conflict = FieldSyncConflict::sole();

        $resolved = app(FieldSyncService::class)->resolveConflict((int) $conflict->id, $actor);

        $this->assertSame(FieldSyncConflict::STATUS_RESOLVED, $resolved->status);
        $this->assertSame($actor->id, (int) $resolved->resolved_by);
        $this->assertNotNull($resolved->resolved_at);
        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', FieldSyncConflict::class)
            ->where('auditable_id', $conflict->id)
            ->where('event', 'resolved')
            ->count());

        try {
            app(FieldSyncService::class)->resolveConflict((int) $conflict->id, $actor);
            $this->fail('Resolve kedua harus SYNC_CONFLICT_NOT_OPEN.');
        } catch (DomainException $e) {
            $this->assertSame('SYNC_CONFLICT_NOT_OPEN', $e->getMessage());
        }
    }

    public function test_sync_after_resolve_reopens_same_conflict_row_when_payload_still_fails(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_CLOSED);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();
        $payload = fn (): array => $this->syncPayload($project, $item, $reportUuid, $entryUuid);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$payload()]])
            ->assertOk()->assertJsonPath('results.0.status', 'conflict');
        $conflict = FieldSyncConflict::sole();

        app(FieldSyncService::class)->resolveConflict((int) $conflict->id, $actor);
        $this->assertSame(FieldSyncConflict::STATUS_RESOLVED, $conflict->fresh()->status);

        // Payload yang sama masih gagal: baris yang sama dibuka
        // kembali Open (fix round 1/5), bukan baris kedua dan
        // bukan baris Resolved yang diam.
        $this->post('/field-sync/batch', ['items' => [$payload()]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PERIOD_CLOSED');

        $this->assertSame(1, FieldSyncConflict::query()->count());
        $reopened = FieldSyncConflict::sole();
        $this->assertSame($conflict->id, $reopened->id);
        $this->assertSame(FieldSyncConflict::STATUS_OPEN, $reopened->status);
        $this->assertSame('PERIOD_CLOSED', $reopened->reason_code);
        $this->assertNull($reopened->resolved_by);
        $this->assertNull($reopened->resolved_at);
    }

    public function test_sync_repeated_failure_with_new_reason_updates_same_conflict_row(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        // Kegagalan pertama: belum ada baris periode Maret.
        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PERIOD_NOT_DEFINED');
        $first = FieldSyncConflict::sole();
        $this->assertSame('10.0000', $first->payload['progress_entries'][0]['period_volume']);

        // Periode ditutup + payload berubah: kegagalan ulang
        // dengan reason berbeda memperbarui baris yang sama —
        // reason_code dan payload mengikuti kegagalan terbaru.
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_CLOSED);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid, '2026-03-05', '42.5000')],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PERIOD_CLOSED');

        $this->assertSame(1, FieldSyncConflict::query()->count());
        $updated = FieldSyncConflict::sole();
        $this->assertSame($first->id, $updated->id);
        $this->assertSame('PERIOD_CLOSED', $updated->reason_code);
        $this->assertSame('42.5000', $updated->payload['progress_entries'][0]['period_volume']);
        $this->assertSame(FieldSyncConflict::STATUS_OPEN, $updated->status);
        $this->assertSame($actor->id, (int) $updated->actor_id);
    }

    public function test_sync_repeated_failure_revives_soft_deleted_conflict_row_same_identity(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_CLOSED);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()->assertJsonPath('results.0.status', 'conflict');
        $conflict = FieldSyncConflict::sole();
        $conflict->delete();

        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()->assertJsonPath('results.0.status', 'conflict');

        // Baris konflik yang sama hidup kembali Open; tetap
        // tepat satu baris termasuk yang terarsip.
        $this->assertSame(1, FieldSyncConflict::withTrashed()->count());
        $revived = FieldSyncConflict::sole();
        $this->assertSame($conflict->id, $revived->id);
        $this->assertSame(FieldSyncConflict::STATUS_OPEN, $revived->status);
        $this->assertNull($revived->deleted_at);
        $this->assertSame(0, DailyReport::query()->count());
    }

    public function test_filament_view_sync_conflict_and_resolve_action(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $conflict = FieldSyncConflict::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'actor_id' => $actor->id,
            'reason_code' => 'PERIOD_CLOSED',
            'payload' => ['project_id' => $project->id, 'report_date' => '2026-03-05'],
        ]);

        $this->actingAs($actor);
        Livewire::test(ViewFieldSyncConflict::class, ['record' => $conflict->id])
            ->assertSee($conflict->client_uuid)
            ->assertSee('PERIOD_CLOSED')
            ->assertActionVisible('resolve')
            ->callAction('resolve');

        $this->assertSame(FieldSyncConflict::STATUS_RESOLVED, $conflict->fresh()->status);
        $this->assertSame($actor->id, (int) $conflict->fresh()->resolved_by);
    }

    public function test_sync_invalid_client_uuid_is_conflict_without_conflict_row(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $payload = $this->syncPayload($project, $item, 'bukan-uuid', (string) Str::uuid());

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$payload]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'SYNC_CLIENT_UUID_INVALID')
            ->assertJsonPath('results.0.client_uuid', 'bukan-uuid');

        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());
    }

    public function test_sync_trashed_report_uuid_is_conflict_not_replay_or_resurrect(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $report = app(DailyReportService::class)->create([
            'project_id' => $project->id, 'report_date' => '2026-03-05',
            'client_uuid' => $reportUuid,
        ], $actor);
        $report->delete();

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'SYNC_CLIENT_UUID_TRASHED');

        $this->assertSame(1, DailyReport::withTrashed()->count());
        $this->assertNotNull(DailyReport::withTrashed()->sole()->deleted_at);
        $this->assertSame(0, ProgressEntry::query()->count());
        $this->assertSame(1, FieldSyncConflict::query()->count());
    }

    public function test_sync_same_uuid_in_other_company_is_a_different_item(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();
        $entryUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, $entryUuid)],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        // Perusahaan lain, proyeknya sendiri, UUID sama: identitas
        // komposit (company_id, client_uuid) — item berbeda (K4).
        $companyB = Company::factory()->create(['code' => 'K2X']);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'code' => 'MDN']);
        $projectB = Project::factory()->create([
            'company_id' => $companyB->id, 'branch_id' => $branchB->id, 'code' => 'PRJ002',
        ]);
        $actorB = User::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
        $actorB->givePermissionTo(['field.daily-reports.create', 'field.progress-entries.create']);
        $this->useCompanyContext($actorB);
        $this->periodRow($companyB, $branchB, $projectB, 3, ProjectPeriod::STATUS_OPEN);
        $itemB = $this->rabItem($companyB, $branchB, $projectB);

        $this->actingAs($actorB);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($projectB, $itemB, $reportUuid, (string) Str::uuid())],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        $this->assertSame(2, DailyReport::query()->count());
        $this->assertSame(2, DailyReport::query()->where('client_uuid', $reportUuid)->count());
        $this->assertSame(0, FieldSyncConflict::query()->count());
    }

    public function test_sync_shop_drawing_gate_is_conflict_detector(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project, flagged: true);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, (string) Str::uuid(), (string) Str::uuid())],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'SHOP_DRAWING_NOT_APPROVED');

        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(1, FieldSyncConflict::query()->count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_sync_failure_after_file_store_cleans_up_item_files(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);

        // Entry existing memegang entryUuid; entry kedua payload
        // menabraknya di ProgressEntryService sesudah entry pertama
        // (dengan berkas) tercipta dalam transaksi item.
        $existingReport = app(DailyReportService::class)->create([
            'project_id' => $project->id, 'report_date' => '2026-03-04',
        ], $actor);
        $takenEntryUuid = (string) Str::uuid();
        app(ProgressEntryService::class)->create([
            'daily_report_id' => $existingReport->id, 'rab_item_id' => $item->id,
            'progress_date' => '2026-03-04', 'period_volume' => '5.0000',
            'client_uuid' => $takenEntryUuid,
        ], $actor);

        $payload = $this->syncPayload(
            $project, $item, (string) Str::uuid(), (string) Str::uuid(), '2026-03-05', '5.0000',
        );
        $payload['progress_entries'][] = [
            'client_uuid' => $takenEntryUuid, 'rab_item_id' => $item->id,
            'progress_date' => '2026-03-05', 'period_volume' => '5.0000',
            'files' => ['photo_during' => UploadedFile::fake()->image('nabrak.jpg')],
        ];

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$payload]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'client_uuid');

        // Rollback DB item + cleanup kunci S3 dari item ini.
        $this->assertSame(1, DailyReport::query()->count());
        $this->assertSame('2026-03-04', DailyReport::sole()->report_date->format('Y-m-d'));
        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(1, FieldSyncConflict::query()->count());
    }

    public function test_sync_replay_uuid_of_other_company_project_is_foreign_conflict(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $reportUuid = (string) Str::uuid();

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, (string) Str::uuid())],
        ])->assertOk()->assertJsonPath('results.0.status', 'created');

        // Aktor company lain menyinkronkan proyek pemilik data:
        // replay lintas company bukan replay sukses, dan baris
        // konflik dicatat atas company aktor (brief langkah 2).
        $companyB = Company::factory()->create(['code' => 'K2X']);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'code' => 'MDN']);
        $actorB = User::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);
        $actorB->givePermissionTo(['field.daily-reports.create', 'field.progress-entries.create']);
        $this->useCompanyContext($actorB);

        $this->actingAs($actorB);
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload($project, $item, $reportUuid, (string) Str::uuid())],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'SYNC_CLIENT_UUID_FOREIGN')
            ->assertJsonPath('results.0.daily_report_id', null);

        $this->assertSame(1, DailyReport::query()->count());
        $conflict = FieldSyncConflict::sole();
        $this->assertSame($companyB->id, (int) $conflict->company_id);
        $this->assertNull($conflict->project_id);
    }

    public function test_sync_undefined_period_and_closed_project_are_conflict_detectors(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $item = $this->rabItem($company, $branch, $project);

        $this->actingAs($actor);

        // Tanpa baris periode sama sekali untuk Mei 2026.
        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload(
                $project, $item, (string) Str::uuid(), (string) Str::uuid(), '2026-05-05',
            )],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PERIOD_NOT_DEFINED');

        // Proyek Closed ditolak sebagai konflik detektor sync.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJCL1', 'status' => Project::STATUS_CLOSED,
        ]);
        $closedItem = $this->rabItem($company, $branch, $closedProject);
        $this->periodRow($company, $branch, $closedProject, 3, ProjectPeriod::STATUS_OPEN);

        $this->post('/field-sync/batch', [
            'items' => [$this->syncPayload(
                $closedProject, $closedItem, (string) Str::uuid(), (string) Str::uuid(),
            )],
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.reason', 'PROJECT_CLOSED');

        $this->assertSame(0, DailyReport::query()->count());
        $this->assertSame(2, FieldSyncConflict::query()->count());
    }

    public function test_sync_without_items_is_validation_error(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $this->actingAs($actor);
        $this->post('/field-sync/batch', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);
    }

    public function test_sync_passes_manpower_and_equipment_through_daily_report_service(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $this->periodRow($company, $branch, $project, 3, ProjectPeriod::STATUS_OPEN);
        $item = $this->rabItem($company, $branch, $project);
        $worker = Worker::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $equipment = Equipment::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        $payload = $this->syncPayload($project, $item, (string) Str::uuid(), (string) Str::uuid());
        $payload['weather'] = 'Cerah';
        $payload['manpower_entries'] = [[
            'worker_id' => $worker->id, 'headcount' => 1, 'trade' => 'Tukang', 'notes' => null,
        ]];
        $payload['equipment_entries'] = [[
            'equipment_id' => $equipment->id, 'operating_hours' => '7.50', 'notes' => null,
        ]];

        $this->actingAs($actor);
        $this->post('/field-sync/batch', ['items' => [$payload]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'created');

        $report = DailyReport::sole();
        $this->assertSame('Cerah', $report->weather);
        $this->assertSame(1, $report->manpowerEntries()->count());
        $this->assertSame($worker->id, (int) $report->manpowerEntries()->sole()->worker_id);
        $this->assertSame(1, $report->equipmentEntries()->count());
        $this->assertSame('7.50', (string) $report->equipmentEntries()->sole()->operating_hours);
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $this->seed(RolesPermissionsSeeder::class);

        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor->givePermissionTo([
            'field.daily-reports.view', 'field.daily-reports.create', 'field.daily-reports.update',
            'field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update',
            'field.sync-conflicts.view', 'field.sync-conflicts.update',
        ]);

        return [$company, $branch, $project, $actor];
    }

    private function rabItem(
        Company $company,
        Branch $branch,
        Project $project,
        string $revisionStatus = RabRevision::STATUS_APPROVED,
        string $volume = '100.0000',
        bool $flagged = false,
    ): RabItem {
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'status' => $revisionStatus,
        ]);

        return RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'volume' => $volume, 'requires_shop_drawing' => $flagged,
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

    /**
     * Payload satu item sinkron persis kontrak brief (UUID tetap
     * dari pemanggil agar replay dapat memakai UUID yang sama
     * dengan instance berkas baru).
     *
     * @return array<string, mixed>
     */
    private function syncPayload(
        Project $project,
        RabItem $item,
        string $reportUuid,
        string $entryUuid,
        string $date = '2026-03-05',
        string $volume = '10.0000',
    ): array {
        return [
            'client_uuid' => $reportUuid,
            'project_id' => $project->id,
            'report_date' => $date,
            'progress_entries' => [[
                'client_uuid' => $entryUuid,
                'rab_item_id' => $item->id,
                'progress_date' => $date,
                'period_volume' => $volume,
                'files' => [
                    'backup_quantity' => UploadedFile::fake()->create('backup.pdf', 12, 'application/pdf'),
                    'photo_during' => UploadedFile::fake()->image('during.jpg'),
                    'photo_after' => UploadedFile::fake()->image('after.jpg'),
                ],
            ]],
        ];
    }
}

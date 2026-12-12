<?php

namespace Tests\Feature\Engineering;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Services\RabRevisionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalChainConfig;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RabApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_two_step_rab_approval_freezes_revision_and_supersedes_previous_approved(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $site = User::factory()->create(['company_id' => $company->id]); $site->assignRole('Pelaksanaan/Site');
        $pm = User::factory()->create(['company_id' => $company->id]); $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $company->id]); $direksi->assignRole('Direksi');
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        $old = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id,
            'status' => 'Approved', 'approved_by' => $pm->id, 'approved_at' => now(),
        ]);
        $oldItem = RabItem::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'rab_revision_id' => $old->id,
            'unit_id' => $unit->id, 'volume' => '5.0000', 'unit_price' => '100000.00', 'weight_percent' => '100.0000',
        ]);

        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB disetujui', $site);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        $request = $service->submitForApproval($revision->id, $site);
        $this->assertSame('Submitted', $revision->fresh()->status);
        $this->assertSame('rab_revision', $request->subject_key);
        $this->assertSame(1, $this->auditCount($revision->id, 'submitted'));

        // Pengajuan kedua selagi Pending ditolak guard Task 1.
        try {
            $service->submitForApproval($revision->id, $site);
            $this->fail('Submit ganda harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('APPROVAL_ALREADY_PENDING', $e->getMessage());
        }

        app(ApprovalService::class)->approve($request->id, $pm->id);
        $this->assertSame('Submitted', $revision->fresh()->status);
        $step = app(ApprovalService::class)->approve($request->id, $direksi->id, 'disetujui');

        $this->assertSame('Approved', $revision->fresh()->status);
        $this->assertSame($direksi->id, $revision->fresh()->approved_by);
        $this->assertSame('Superseded', $old->fresh()->status);
        // Revisi lama beku: angka dan penanda persetujuannya tidak berubah.
        $this->assertSame('5.0000', bcadd($oldItem->fresh()->volume, '0', 4));
        $this->assertSame('100.0000', bcadd($oldItem->fresh()->weight_percent, '0', 4));
        $this->assertSame($pm->id, $old->fresh()->approved_by);
        $this->assertSame(1, $this->auditCount($revision->id, 'approved'));
        $this->assertSame(1, $this->auditCount($old->id, 'superseded'));
        $this->assertSame(0, $this->auditCount($revision->id, 'updated'));
        $this->assertSame(0, $this->auditCount($old->id, 'updated'));

        // Revisi Approved tidak dapat diedit lagi lewat service.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('RAB_REVISION_NOT_DRAFT');
        $service->addItem($revision->id, [
            'code' => 'B', 'name' => 'B', 'unit_id' => $unit->id,
            'volume' => '1.0000', 'unit_price' => '1.00', 'currency_code' => 'IDR',
        ], $site);
    }

    public function test_rab_rejection_stores_reason_and_revision_can_be_resubmitted(): void
    {
        [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB ditolak', $site);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        $request = $service->submitForApproval($revision->id, $site);
        app(ApprovalService::class)->reject($request->id, $pm->id, 'Volume belum sesuai gambar.');

        // Brief Task 6 (semantik dikunci): reject -> status Rejected +
        // rejection_reason; revisi Rejected dapat diajukan ulang.
        // (Ruling koreksi Oscar pra-review menarik parafrase dispatch
        // yang menyebut Draft.)
        $this->assertSame('Rejected', $revision->fresh()->status);
        $this->assertSame('Volume belum sesuai gambar.', $revision->fresh()->rejection_reason);
        $this->assertSame(1, $this->auditCount($revision->id, 'rejected'));

        $request2 = $service->submitForApproval($revision->id, $site);
        $this->assertNotSame($request->id, $request2->id);
        $this->assertSame('Pending', $request2->status);
        $this->assertSame('Submitted', $revision->fresh()->status);
    }

    public function test_empty_revision_cannot_be_submitted_for_approval(): void
    {
        [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'Kosong', $site);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('RAB_REVISION_EMPTY');
        $service->submitForApproval($revision->id, $site);
    }

    public function test_rab_submit_derives_request_scope_from_revision_not_actor(): void
    {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'currency_code' => 'IDR',
        ]);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        // Aktor branch-null mengajukan revisi ber-branch JKT.
        $site = User::factory()->create(['company_id' => $company->id, 'branch_id' => null]); $site->assignRole('Pelaksanaan/Site');
        $pm = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]); $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $company->id]); $direksi->assignRole('Direksi');
        $this->useCompanyContext($site);

        // Chain level company 1 langkah vs chain cabang JKT 2 langkah:
        // submit harus memakai chain cabang dari scope revisi.
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
        ]);
        ApprovalChainConfig::query()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'subject_key' => 'rab_revision',
            'steps' => [
                ['role' => 'Project Manager', 'label' => 'Project Manager'],
                ['role' => 'Direksi', 'label' => 'Direksi'],
            ],
            'is_active' => true,
        ]);

        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB cabang', $site);
        $this->assertSame($branch->id, (int) $revision->branch_id);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        $request = $service->submitForApproval($revision->id, $site);

        $this->assertSame((int) $company->id, (int) $request->company_id);
        $this->assertSame((int) $branch->id, (int) $request->branch_id);
        $this->assertSame(2, $request->steps()->count());
    }

    public function test_submit_without_chain_rolls_back_status_and_audit(): void
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $site = User::factory()->create(['company_id' => $company->id]); $site->assignRole('Pelaksanaan/Site');
        $this->useCompanyContext($site);

        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB tanpa chain', $site);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        try {
            $service->submitForApproval($revision->id, $site);
            $this->fail('Submit tanpa chain harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('APPROVAL_CHAIN_NOT_CONFIGURED', $e->getMessage());
        }

        $this->assertSame('Draft', $revision->fresh()->status);
        $this->assertSame(0, $this->auditCount($revision->id, 'submitted'));
        $this->assertSame(0, ApprovalRequest::query()->where('subject_id', $revision->id)->count());
    }

    public function test_revision_with_zero_volume_item_cannot_be_submitted(): void
    {
        [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB volume nol', $site);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '0.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        try {
            $service->submitForApproval($revision->id, $site);
            $this->fail('Revisi bervolume nol harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_REVISION_INVALID_ITEMS', $e->getMessage());
        }

        $this->assertSame('Draft', $revision->fresh()->status);
        $this->assertSame(0, $this->auditCount($revision->id, 'submitted'));
    }

    public function test_approved_or_superseded_revision_is_not_submittable(): void
    {
        [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
        $approved = RabRevision::factory()->create([
            'company_id' => $company->id, 'project_id' => $project->id, 'status' => 'Approved',
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('RAB_REVISION_NOT_SUBMITTABLE');
        app(RabRevisionService::class)->submitForApproval($approved->id, $site);
    }

    public function test_maker_cannot_approve_own_rab_revision_even_with_step_role(): void
    {
        [$company, $project, $unit, $site, $pm, $direksi] = $this->rabFixture();
        $site->assignRole('Project Manager');

        $service = app(RabRevisionService::class);
        $revision = $service->createDraft($project->id, 'RAB maker', $site);
        $service->addItem($revision->id, [
            'code' => 'A', 'name' => 'Item A', 'unit_id' => $unit->id,
            'volume' => '10.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
        ], $site);

        $request = $service->submitForApproval($revision->id, $site);

        try {
            app(ApprovalService::class)->approve($request->id, $site->id);
            $this->fail('Self-approval harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
        }

        $this->assertSame('Submitted', $revision->fresh()->status);
        $this->assertSame('Pending', $request->fresh()->status);
    }

    /**
     * @return array{Company, Project, Unit, User, User, User}
     */
    private function rabFixture(): array
    {
        $company = Company::factory()->create();
        $project = Project::factory()->create(['company_id' => $company->id, 'currency_code' => 'IDR']);
        $unit = Unit::factory()->create(['company_id' => $company->id]);
        $site = User::factory()->create(['company_id' => $company->id]); $site->assignRole('Pelaksanaan/Site');
        $pm = User::factory()->create(['company_id' => $company->id]); $pm->assignRole('Project Manager');
        $direksi = User::factory()->create(['company_id' => $company->id]); $direksi->assignRole('Direksi');
        $this->useCompanyContext($site);
        app(ApprovalConfigService::class)->seedDefault('rab_revision', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);

        return [$company, $project, $unit, $site, $pm, $direksi];
    }

    private function auditCount(int $revisionId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', RabRevision::class)
            ->where('auditable_id', $revisionId)
            ->where('event', $event)
            ->count();
    }
}

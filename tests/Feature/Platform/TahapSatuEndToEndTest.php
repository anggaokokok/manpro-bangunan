<?php

namespace Tests\Feature\Platform;

use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Services\AuditLogger;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bukti kriteria selesai Tahap 1 (spec §12) pada data contoh: login
 * per peran ter-seed, master lengkap, attachment berversi bernomor,
 * approval berantai termasuk kasus ditolak dan tanpa hak akses.
 */
class TahapSatuEndToEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_tahap1_criteria_end_to_end_on_example_data(): void
    {
        // === Arrange: company, branch, peran, rantai approval, master === // (1)
        $this->seed(RolesPermissionsSeeder::class);
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $site = $this->user('Pelaksanaan/Site', $company->id, $branch->id);
        $pm = $this->user('Project Manager', $company->id, $branch->id);
        $direksi = $this->user('Direksi', $company->id, null);
        $outsiderBranchB = $this->user('Pelaksanaan/Site', $company->id, $branchB->id);
        // Ruling P-19: isolasi policy diuji terpisah dari ketiadaan
        // permission — outsider memegang tepat permission view Client
        // (tanpa Direksi), sehingga can('view') === false terbukti
        // karena scope, bukan karena permission hilang.
        $outsiderBranchB->givePermissionTo('master.clients.view');
        app(ApprovalConfigService::class)->seedDefault('document_attachment', $company->id, [
            ['role' => 'Project Manager', 'label' => 'Project Manager'],
            ['role' => 'Direksi', 'label' => 'Direksi'],
        ]);
        $this->useCompanyContext($site);

        // === Act 1: master + attachment berversi bernomor (2) ===
        $client = Client::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'CLI-01']);
        Storage::fake('s3');
        $service = app(DocumentAttachmentService::class);
        $key = $service->storeFile(UploadedFile::fake()->image('bukti.jpg'), $company->id);
        $attachment = $service->attach(Company::class, $company->id, 'other', $key, $site->id, 'PT Contoh');
        $service->submit($attachment->id, $site->id);
        $this->assertMatchesRegularExpression('/^KNS-JKT-PRJ-ATTACHMENT-\d{4}-000001$/', $attachment->register_number);

        // === Act 2: approval ditolak untuk pembuatnya sendiri (kasus ditolak #1) ===
        $request = app(ApprovalService::class)->submit(DocumentAttachment::class, $attachment->id, 'document_attachment', $site->id);
        try {
            app(ApprovalService::class)->approve($request->id, $site->id);
            $this->fail('Self-approval harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('SELF_APPROVAL_FORBIDDEN', $e->getMessage());
        }

        // === Act 3: approval sah dua langkah; attachment menjadi Approved ===
        app(ApprovalService::class)->approve($request->id, $pm->id);
        app(ApprovalService::class)->approve($request->id, $direksi->id);
        $this->assertSame('Approved', $attachment->fresh()->status);
        $this->assertTrue(app(ApprovalService::class)->isApproved($request->id));

        // === Assert: audit before/after untuk approval dan attachment (3) ===
        $approvalLogs = app(AuditLogger::class)->forModel(ApprovalRequest::class, $request->id);
        $this->assertNotEmpty($approvalLogs->where('event', 'approved'));
        $attachmentLogs = app(AuditLogger::class)->forModel(DocumentAttachment::class, $attachment->id);
        $this->assertNotEmpty($attachmentLogs->where('event', 'submitted'));
        $this->assertNotEmpty($attachmentLogs->where('event', 'approved'));

        // === Assert: tanpa hak akses lintas cabang (kasus tanpa hak) ===
        $this->useCompanyContext($outsiderBranchB);
        $this->assertSame([], Client::query()->pluck('name')->all());
        $this->assertFalse($outsiderBranchB->can('view', $client));

        // === Assert: penolakan berantai (kasus ditolak #2) ===
        $this->useCompanyContext($site);
        $attachment2 = $service->attach(Company::class, $company->id, 'other', $key, $site->id, 'PT Contoh');
        $service->submit($attachment2->id, $site->id);
        $request2 = app(ApprovalService::class)->submit(DocumentAttachment::class, $attachment2->id, 'document_attachment', $site->id);
        app(ApprovalService::class)->reject($request2->id, $pm->id, 'tidak lengkap');
        $this->assertSame('Rejected', $attachment2->fresh()->status);
        $this->assertSame('tidak lengkap', $attachment2->fresh()->rejection_reason);
    }

    private function user(string $role, ?int $companyId, ?int $branchId): User
    {
        $user = User::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);
        $user->assignRole($role);

        return $user;
    }
}

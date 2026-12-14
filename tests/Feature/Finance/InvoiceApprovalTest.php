<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Periods\Services\PeriodLockService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_submit_allocates_invoice_number_and_approval_marks_invoice_approved(): void
    {
        // Chain dikonfigurasi: ApprovalConfigService::seedDefault('invoice', company, [['role' => 'Direksi', 'label' => 'Direksi']]).
        // Maker != checker (dua user berbeda, keduanya Direksi).
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);

        $request = $service->submitForApproval((int) $invoice->id, $maker);

        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice->fresh()->number);
        $this->assertSame('Submitted', $invoice->fresh()->status);
        $this->assertSame((int) $maker->id, (int) $invoice->fresh()->submitted_by);
        $this->assertNotNull($invoice->fresh()->submitted_at);
        $this->assertNull($invoice->fresh()->rejection_reason);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(1, $this->registryCount());

        // Tepat satu audit manual `submitted`; observer generik ditekan.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'submitted'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));

        // Pengajuan kedua saat request masih Pending ditolak guard existing.
        $this->assertDomainCode(
            fn () => $service->submitForApproval((int) $invoice->id, $maker),
            'APPROVAL_ALREADY_PENDING',
        );
        $this->assertSame('Submitted', $invoice->fresh()->status);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'submitted'));

        app(ApprovalService::class)->approve($request->id, (int) $checker->id);

        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame((int) $checker->id, (int) $invoice->fresh()->approved_by);
        $this->assertNotNull($invoice->fresh()->approved_at);
        $this->assertNull($invoice->fresh()->rejection_reason);
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->fresh()->status);

        // Tepat satu audit manual `approved`; tanpa `updated` generik.
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'approved'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));
    }

    public function test_submit_rechecks_cumulative_guard_before_number_allocation(): void
    {
        // Draft dibuat saat currentValue kontrak masih cukup; amendment negatif
        // Approved sesudahnya menurunkan currentValue di bawah gross tersimpan:
        // submit menolak INVOICE_EXCEEDS_CONTRACT_VALUE dan registry numbering
        // INVOICE tetap kosong (penolakan sebelum alokasi).
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $this->assertSame('8000000.00', $invoice->gross_amount);

        ContractAmendment::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'contract_id' => $contract->id,
            'source_rab_revision_id' => $item->rab_revision_id,
            'change_amount' => '-95000000.00',
            'status' => ContractAmendment::STATUS_APPROVED,
        ]);
        $this->assertSame('5000000.00', $contract->fresh()->currentValue());

        $this->assertDomainCode(
            fn () => $service->submitForApproval((int) $invoice->id, $maker),
            'INVOICE_EXCEEDS_CONTRACT_VALUE',
        );

        $this->assertSame(0, $this->registryCount());
        $this->assertSame('Draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->number);
        $this->assertNull($invoice->fresh()->submitted_by);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'submitted'));
    }

    public function test_submit_rejects_when_trigger_opname_no_longer_approved(): void
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);

        $opname1->forceFill(['status' => OpnamePeriod::STATUS_DRAFT])->saveQuietly();

        $this->assertDomainCode(
            fn () => $service->submitForApproval((int) $invoice->id, $maker),
            'INVOICE_OPNAME_NOT_APPROVED',
        );
        $this->assertSame(0, $this->registryCount());
        $this->assertSame('Draft', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->number);
    }

    public function test_self_approval_is_rejected_by_approval_service(): void
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, (int) $maker->id),
            'SELF_APPROVAL_FORBIDDEN',
        );

        $this->assertSame('Submitted', $invoice->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'approved'));
    }

    public function test_final_approval_rechecks_period_and_closed_project(): void
    {
        // PeriodLockService::lock periode invoice_date sesudah submit ->
        // approve final ditolak PERIOD_CLOSED; invoice + request tetap
        // Submitted/Pending (transaksi keputusan rollback utuh).
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $period = $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);

        app(PeriodLockService::class)->lock((int) $period->id, (int) $maker->id);

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, (int) $checker->id),
            'PERIOD_CLOSED',
        );

        $this->assertSame('Submitted', $invoice->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'approved'));
    }

    public function test_final_approval_rechecks_closed_project_after_submit(): void
    {
        // Skenario terpisah: proyek menjadi Closed sesudah submit ->
        // approve final ditolak PROJECT_CLOSED.
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);

        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $this->assertDomainCode(
            fn () => app(ApprovalService::class)->approve($request->id, (int) $checker->id),
            'PROJECT_CLOSED',
        );

        $this->assertSame('Submitted', $invoice->fresh()->status);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'approved'));
    }

    public function test_rejected_invoice_can_be_resubmitted_keeping_number(): void
    {
        // Reject dengan alasan -> Rejected + rejection_reason, nomor tetap;
        // submit ulang oleh maker lain -> Submitted dengan nomor sama persis.
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);
        $number = $invoice->fresh()->number;
        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $number);

        app(ApprovalService::class)->reject($request->id, (int) $checker->id, 'Berkas termin belum lengkap, perbaiki dulu.');

        $rejected = $invoice->fresh();
        $this->assertSame('Rejected', $rejected->status);
        $this->assertSame('Berkas termin belum lengkap, perbaiki dulu.', $rejected->rejection_reason);
        $this->assertSame($number, $rejected->number);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'rejected'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));

        $maker2 = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $request2 = $service->submitForApproval((int) $invoice->id, $maker2);

        $resubmitted = $invoice->fresh();
        $this->assertSame('Submitted', $resubmitted->status);
        $this->assertSame($number, $resubmitted->number);
        $this->assertSame((int) $maker2->id, (int) $resubmitted->submitted_by);
        $this->assertNull($resubmitted->rejection_reason);
        $this->assertSame(1, $this->registryCount());
        $this->assertSame(2, $this->auditCount(Invoice::class, (int) $invoice->id, 'submitted'));

        app(ApprovalService::class)->approve($request2->id, (int) $checker->id);
        $this->assertSame('Approved', $invoice->fresh()->status);
    }

    public function test_submit_without_configured_chain_burns_no_number(): void
    {
        // APPROVAL_CHAIN_NOT_CONFIGURED sebelum alokasi; nomor berikutnya
        // tetap urut pertama sesudah rantai dikonfigurasi.
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);

        $this->assertDomainCode(
            fn () => $service->submitForApproval((int) $invoice->id, $maker),
            'APPROVAL_CHAIN_NOT_CONFIGURED',
        );

        $this->assertNull($invoice->fresh()->number);
        $this->assertSame('Draft', $invoice->fresh()->status);
        $this->assertSame(0, $this->registryCount());

        $this->seedInvoiceChain($company);
        $service->submitForApproval((int) $invoice->id, $maker);

        $this->assertSame('KNS-JKT-PRJ001-INVOICE-2026-000001', $invoice->fresh()->number);
        $this->assertSame(1, $this->registryCount());
    }

    public function test_transition_to_paid_requires_approved_status_and_complete_berkas_gate(): void
    {
        // Tanpa transaksi termin apa pun kumulatif 0 -> false; sesudah berkas
        // lengkap pun tetap false sampai ada penerimaan — gerbang penuh
        // dibuktikan Task 4.
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);

        // Status bukan Approved -> false tanpa tulis.
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Draft', $invoice->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));

        $request = $service->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $approved = $invoice->fresh();
        $this->assertSame('Approved', $approved->status);

        // Kumulatif diterima 0 < net -> false, status tetap Approved.
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Approved', $invoice->fresh()->status);

        // Urutan gate §7.3: BA dulu, lalu dokumen invoice.
        $this->assertDomainCode(
            fn () => $service->assertPaidGateSatisfied($invoice->fresh()),
            'INVOICE_BA_REQUIRED',
        );

        $service->attachBerkas(
            (int) $invoice->id, 'signed_minutes', UploadedFile::fake()->create('ba-termin.pdf', 120, 'application/pdf'), $maker, 'Owner Representative',
        );
        $this->assertDomainCode(
            fn () => $service->assertPaidGateSatisfied($invoice->fresh()),
            'INVOICE_DOCUMENT_REQUIRED',
        );
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));

        $service->attachBerkas(
            (int) $invoice->id, 'invoice_document', UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf'), $maker,
        );
        $service->assertPaidGateSatisfied($invoice->fresh());

        // Berkas lengkap tetapi belum ada penerimaan kas -> tetap false.
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Approved', $invoice->fresh()->status);
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
    }

    public function test_transition_to_paid_succeeds_when_fully_settled_and_gate_complete(): void
    {
        Storage::fake('s3');
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $this->periodRow($company, $branch, $project, 4, ProjectPeriod::STATUS_OPEN);
        $this->seedInvoiceChain($company);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);

        $service->attachBerkas(
            (int) $invoice->id, 'signed_minutes', UploadedFile::fake()->create('ba-termin.pdf', 120, 'application/pdf'), $maker, 'Owner Representative',
        );
        $service->attachBerkas(
            (int) $invoice->id, 'invoice_document', UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf'), $maker,
        );

        // Penerimaan parsial: kumulatif < net -> false.
        $this->terminReceipt($company, $branch, $project, $invoice, $maker, '3000000.00');
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Approved', $invoice->fresh()->status);

        // Pelunasan penuh: transisi Paid + tepat satu audit manual `paid`.
        $this->terminReceipt($company, $branch, $project, $invoice, $maker, '4600000.00');
        $this->assertTrue($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
        $this->assertSame(0, $this->auditCount(Invoice::class, (int) $invoice->id, 'updated'));

        // Paid terminal: panggilan ulang false tanpa audit baru.
        $this->assertFalse($service->transitionToPaidIfSettled((int) $invoice->id, $maker));
        $this->assertSame('Paid', $invoice->fresh()->status);
        $this->assertSame(1, $this->auditCount(Invoice::class, (int) $invoice->id, 'paid'));
    }

    public function test_paid_gate_checks_opname_before_berkas_documents(): void
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1] = $this->scenarioWithApprovedOpname('40.0000');
        $this->useCompanyContext($maker);
        $service = app(InvoiceService::class);
        $invoice = $this->draftInvoice($opname1, $maker);

        // Opname tidak lagi Approved didahulukan atas BA yang juga belum ada.
        $opname1->forceFill(['status' => OpnamePeriod::STATUS_DRAFT])->saveQuietly();
        $this->assertDomainCode(
            fn () => $service->assertPaidGateSatisfied($invoice->fresh()),
            'INVOICE_OPNAME_NOT_APPROVED',
        );

        $opname1->forceFill(['status' => OpnamePeriod::STATUS_APPROVED])->saveQuietly();
        $this->assertDomainCode(
            fn () => $service->assertPaidGateSatisfied($invoice->fresh()),
            'INVOICE_BA_REQUIRED',
        );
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

    private function registryCount(): int
    {
        return IssuedDocumentNumber::query()->where('document_type', 'INVOICE')->count();
    }

    private function seedInvoiceChain(Company $company): void
    {
        app(ApprovalConfigService::class)->seedDefault('invoice', (int) $company->id, [
            ['role' => 'Direksi', 'label' => 'Direksi'],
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

    private function draftInvoice(OpnamePeriod $opname, User $actor): Invoice
    {
        return app(InvoiceService::class)->createDraft([
            'opname_period_id' => $opname->id,
            'invoice_date' => '2026-04-05',
        ], $actor);
    }

    private function terminReceipt(Company $company, Branch $branch, Project $project, Invoice $invoice, User $actor, string $amount): void
    {
        FinancialTransaction::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_IN,
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'transaction_date' => '2026-04-10',
            'amount' => $amount,
            'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000',
            'amount_project_currency' => $amount,
            'allocation_amount' => $amount,
            'allocation_currency_code' => 'IDR',
            'invoice_id' => $invoice->id,
            'recorded_by' => $actor->id,
        ]);
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User, User}
     */
    private function scenario(string $contractValue = '100000000.00'): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'value' => $contractValue, 'currency_code' => 'IDR', 'retention_percent' => '5.00',
        ]);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'volume' => '100.0000', 'unit_price' => '200000.00',
            'currency_code' => 'IDR',
        ]);
        $maker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $maker->assignRole('Direksi');
        $checker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $checker->assignRole('Direksi');

        return [$company, $branch, $project, $contract, $item, $maker, $checker];
    }

    /**
     * @return array{Company, Branch, Project, Contract, RabItem, User, User, OpnamePeriod}
     */
    private function scenarioWithApprovedOpname(string $volume, string $contractValue = '100000000.00'): array
    {
        [$company, $branch, $project, $contract, $item, $maker, $checker] = $this->scenario($contractValue);
        $opname1 = $this->makeApprovedOpname($company, $branch, $project, $item, $maker, '2026-03-01', '2026-03-31', $volume);

        return [$company, $branch, $project, $contract, $item, $maker, $checker, $opname1];
    }

    private function makeOpname(Company $company, Branch $branch, Project $project, string $start, string $end, string $status): OpnamePeriod
    {
        return OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'period_start' => $start, 'period_end' => $end, 'status' => $status,
        ]);
    }

    private function makeApprovedOpname(Company $company, Branch $branch, Project $project, RabItem $item, User $actor, string $start, string $end, string $volume): OpnamePeriod
    {
        return $this->makeOpnameEntry($company, $branch, $project, $item, $actor, $start, $end, $volume, OpnamePeriod::STATUS_APPROVED, ProgressEntry::STATUS_APPROVED);
    }

    private function makeOpnameEntry(Company $company, Branch $branch, Project $project, RabItem $item, User $actor, string $start, string $end, string $volume, string $opnameStatus, string $entryStatus): OpnamePeriod
    {
        $opname = $this->makeOpname($company, $branch, $project, $start, $end, $opnameStatus);
        $dailyReport = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'report_date' => $start, 'reported_by' => $actor->id,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'daily_report_id' => $dailyReport->id, 'rab_item_id' => $item->id, 'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => $start, 'period_volume' => $volume,
            'cumulative_volume' => null, 'status' => $entryStatus,
        ]);

        return $opname;
    }
}

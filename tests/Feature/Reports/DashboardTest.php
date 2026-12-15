<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\Project;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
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
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Services\PayableService;
use App\Domains\Reports\Filament\Widgets\AttentionProjectsWidget;
use App\Domains\Reports\Filament\Widgets\DashboardStatsWidget;
use App\Domains\Reports\Services\DashboardService;
use App\Domains\Reports\Services\SCurveService;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_totals_match_owner_service_outstanding(): void
    {
        // Review Focus 1. Dua proyek Active terbaca + satu proyek Closed + satu proyek company lain.
        // Invoice Approved A net 10000000.00 received 4000000.00 -> piutang proyek A 6000000.00.
        // Payable Open B 7500000.00 - alokasi 2500000.00 -> hutang 5000000.00.
        // Assert: summary()['receivable_by_currency']['IDR'] === gabungan manual
        // InvoiceService::outstandingByCurrency(A)+...(B); payable serupa vs PayableService.
        // Proyek Closed/company lain tidak masuk populasi (count & totals membuktikannya).
        [$company, $branch, $actor] = $this->companyWithBranch('DTA');
        $projectA = $this->makeProject($company, $branch, 'PRJ-A01');
        $projectB = $this->makeProject($company, $branch, 'PRJ-B01');
        $closed = $this->makeProject($company, $branch, 'PRJ-C01', status: Project::STATUS_CLOSED);
        $otherCompany = Company::factory()->create(['code' => 'DTX']);
        $otherProject = $this->makeProject($otherCompany, null, 'PRJ-D01');

        $invoiceA = $this->makeInvoice($projectA, Invoice::STATUS_APPROVED, '10000000.00', 'INV-A01', '2026-04-05');
        $this->makeCash($projectA, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $invoiceA->id,
            'allocation_amount' => '4000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '4000000.00', 'amount_project_currency' => '4000000.00', 'transaction_date' => '2026-04-10',
        ]);
        $invoiceB = $this->makeInvoice($projectB, Invoice::STATUS_APPROVED, '1000000.00', 'INV-B01', '2026-04-06');
        $payableB = $this->makePayable($projectB, '75.0000', '100000.00');
        $this->makeCash($projectB, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
            'payable_id' => $payableB->id,
            'allocation_amount' => '2500000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '2500000.00', 'amount_project_currency' => '2500000.00', 'transaction_date' => '2026-04-12',
        ]);
        $this->makePayable($projectA, '10.0000', '100000.00');

        // Pengecoh populasi: Closed dan company lain punya saldo besar.
        $this->makeInvoice($closed, Invoice::STATUS_APPROVED, '9000000.00', 'INV-C01', '2026-04-05');
        $this->makePayable($closed, '90.0000', '100000.00');
        $this->makeInvoice($otherProject, Invoice::STATUS_APPROVED, '8000000.00', 'INV-D01', '2026-04-05');
        $this->makePayable($otherProject, '80.0000', '100000.00');

        $summary = app(DashboardService::class)->summary($actor, new DateTimeImmutable('2026-04-30'));

        $expectedReceivable = $this->mergeOwnerTotals([
            app(InvoiceService::class)->outstandingByCurrency((int) $projectA->id),
            app(InvoiceService::class)->outstandingByCurrency((int) $projectB->id),
        ]);
        $expectedPayable = $this->mergeOwnerTotals([
            app(PayableService::class)->outstandingByCurrency((int) $projectA->id),
            app(PayableService::class)->outstandingByCurrency((int) $projectB->id),
        ]);

        $this->assertSame(2, $summary['active_project_count']);
        $this->assertSame($expectedReceivable, $summary['receivable_by_currency']);
        $this->assertSame(['IDR' => '7000000.00'], $summary['receivable_by_currency']);
        $this->assertSame($expectedPayable, $summary['payable_by_currency']);
        $this->assertSame(['IDR' => '6000000.00'], $summary['payable_by_currency']);
        $this->assertSame('INV-B01', (string) $invoiceB->number);
    }

    public function test_summary_cards_are_derived_from_operational_rows(): void
    {
        [$company, $branch, $actor] = $this->companyWithBranch('DTS');
        $project = $this->makeProject($company, $branch, 'PRJ-S01');
        $closed = $this->makeProject($company, $branch, 'PRJ-S02', status: Project::STATUS_CLOSED);
        $contract = $this->makeContract($project, '100000000.00', 'IDR', 'CTR-S01');
        $sourceRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        ContractAmendment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'contract_id' => $contract->id,
            'source_rab_revision_id' => $sourceRevision->id, 'rab_revision_id' => null,
            'change_amount' => '5000000.00', 'status' => ContractAmendment::STATUS_APPROVED,
        ]);
        ContractAmendment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'contract_id' => $contract->id,
            'source_rab_revision_id' => $sourceRevision->id, 'rab_revision_id' => null,
            'change_amount' => '7000000.00', 'status' => ContractAmendment::STATUS_DRAFT,
        ]);

        // Kas masuk bulan acOf saja; bulan lain / arah out / proyek Closed tidak masuk.
        $this->makeCash($project, $actor, [
            'amount' => '3000000.00', 'amount_project_currency' => '3000000.00', 'transaction_date' => '2026-04-10',
        ]);
        $this->makeCash($project, $actor, [
            'amount' => '9000000.00', 'amount_project_currency' => '9000000.00', 'transaction_date' => '2026-03-10',
        ]);
        $this->makeCash($project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => '4000000.00', 'amount_project_currency' => '4000000.00', 'transaction_date' => '2026-04-11',
        ]);
        $this->makeCash($closed, $actor, [
            'amount' => '777000.00', 'amount_project_currency' => '777000.00', 'transaction_date' => '2026-04-12',
        ]);

        $invoice = $this->makeInvoice($project, Invoice::STATUS_APPROVED, '1000000.00', 'INV-S01', '2026-04-05');
        $this->pendingApproval($company, $branch, Invoice::class, (int) $invoice->id, $actor);
        $this->pendingApproval($company, $branch, RabRevision::class, (int) $sourceRevision->id, $actor);
        $this->pendingApproval($company, $branch, Invoice::class, (int) $invoice->id, $actor, ApprovalRequest::STATUS_APPROVED);
        $otherCompany = Company::factory()->create(['code' => 'DSO']);
        $this->pendingApproval($otherCompany, null, Invoice::class, (int) $invoice->id, $actor);

        $summary = app(DashboardService::class)->summary($actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame('2026-04-30', $summary['as_of']);
        $this->assertSame(1, $summary['active_project_count']);
        $this->assertSame(['IDR' => '105000000.00'], $summary['contract_value_by_currency']);
        $this->assertSame(['IDR' => bcadd($contract->currentValue(), '0', 2)], $summary['contract_value_by_currency']);
        $this->assertSame(['IDR' => '3000000.00'], $summary['cash_in_current_month_by_currency']);
        $this->assertSame(2, $summary['pending_approval_count']);
    }

    public function test_attention_projects_sorted_worst_schedule_variance_first_with_last_invoice_and_pending_counts(): void
    {
        [$company, $branch, $actor] = $this->companyWithBranch('DTN');
        $worst = $this->makeProject($company, $branch, 'PRJ-ZZZ');
        $mid = $this->makeProject($company, $branch, 'PRJ-MMM');
        $noRevision = $this->makeProject($company, $branch, 'PRJ-AAA');
        $closed = $this->makeProject($company, $branch, 'PRJ-CCC', status: Project::STATUS_CLOSED);

        $worstRevision = $this->scheduleProject($worst, $actor, '50.000000', '32.0000');
        $this->scheduleProject($mid, $actor, '50.000000', '48.0000');
        $this->scheduleProject($closed, $actor, '50.000000', '1.0000');

        // Termin terakhir: tanggal sama -> id terbesar menang; Draft terbaru diabaikan.
        $this->makeInvoice($worst, Invoice::STATUS_APPROVED, '1000000.00', 'INV-W01', '2026-03-10');
        $invoiceWorstLast = $this->makeInvoice($worst, Invoice::STATUS_PAID, '2000000.00', 'INV-W02', '2026-04-10');
        $this->makeInvoice($worst, Invoice::STATUS_DRAFT, '3000000.00', 'INV-W03', '2026-04-20');
        $this->makeInvoice($mid, Invoice::STATUS_APPROVED, '1500000.00', 'INV-M01', '2026-04-01');
        $this->makeInvoice($noRevision, Invoice::STATUS_DRAFT, '500000.00', 'INV-N01', '2026-04-15');

        $this->pendingApproval($company, $branch, Invoice::class, (int) $invoiceWorstLast->id, $actor);
        $this->pendingApproval($company, $branch, RabRevision::class, (int) $worstRevision->id, $actor);
        $midOpname = OpnamePeriod::query()->where('project_id', $mid->id)->orderBy('id')->firstOrFail();
        $this->pendingApproval($company, $branch, OpnamePeriod::class, (int) $midOpname->id, $actor);
        // Subjek tanpa proyek: terhitung global, tidak ke proyek mana pun.
        $attachment = DocumentAttachment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => null,
        ]);
        $this->pendingApproval($company, $branch, DocumentAttachment::class, (int) $attachment->id, $actor);
        // Tipe tak dikenal diabaikan per proyek.
        $this->pendingApproval($company, $branch, 'App\\Domains\\Nope\\UnknownSubject', 999999, $actor);

        $rows = app(DashboardService::class)->attentionProjects($actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame(['PRJ-ZZZ', 'PRJ-MMM', 'PRJ-AAA'], array_column($rows, 'project_code'));
        $this->assertSame(
            ['project_id', 'project_code', 'project_name', 'currency_code', 'schedule_variance_percent', 'cost_variance_amount', 'actual_cumulative_percent', 'last_invoice_number', 'last_invoice_date', 'pending_approval_count', 'end_date'],
            array_keys($rows[0]),
        );
        $this->assertSame('-18.0000', $rows[0]['schedule_variance_percent']);
        $this->assertSame('32.0000', $rows[0]['actual_cumulative_percent']);
        $this->assertSame('INV-W02', $rows[0]['last_invoice_number']);
        $this->assertSame('2026-04-10', $rows[0]['last_invoice_date']);
        $this->assertSame(2, $rows[0]['pending_approval_count']);
        $this->assertSame('-2.0000', $rows[1]['schedule_variance_percent']);
        $this->assertSame('INV-M01', $rows[1]['last_invoice_number']);
        $this->assertSame(1, $rows[1]['pending_approval_count']);
        $this->assertNull($rows[2]['schedule_variance_percent']);
        $this->assertSame('0.0000', $rows[2]['actual_cumulative_percent']);
        $this->assertSame('0.00', $rows[2]['cost_variance_amount']);
        $this->assertNull($rows[2]['last_invoice_number']);
        $this->assertNull($rows[2]['last_invoice_date']);
        $this->assertSame(0, $rows[2]['pending_approval_count']);

        $curve = app(SCurveService::class)->forProject((int) $worst->id, $actor, new DateTimeImmutable('2026-04-30'));
        $this->assertSame($curve['deviation']['cost_variance_amount'], $rows[0]['cost_variance_amount']);
    }

    public function test_multi_currency_totals_are_grouped_never_summed_across_currencies(): void
    {
        [$company, $branch, $actor] = $this->companyWithBranch('DMC');
        $idr = $this->makeProject($company, $branch, 'PRJ-IDR', currency: 'IDR');
        $usd = $this->makeProject($company, $branch, 'PRJ-USD', currency: 'USD');
        $this->makeContract($idr, '100000000.00', 'IDR', 'CTR-IDR');
        $usdContract = $this->makeContract($usd, '200000.00', 'USD', 'CTR-USD');
        $usdRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $usd->id,
        ]);
        ContractAmendment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'contract_id' => $usdContract->id,
            'source_rab_revision_id' => $usdRevision->id, 'rab_revision_id' => null,
            'change_amount' => '50000.00', 'status' => ContractAmendment::STATUS_APPROVED,
        ]);

        $invoiceIdr = $this->makeInvoice($idr, Invoice::STATUS_APPROVED, '10000000.00', 'INV-IDR', '2026-04-05', 'IDR');
        $this->makeCash($idr, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT, 'invoice_id' => $invoiceIdr->id,
            'allocation_amount' => '4000000.00', 'allocation_currency_code' => 'IDR',
            'amount' => '4000000.00', 'amount_project_currency' => '4000000.00', 'transaction_date' => '2026-04-10',
        ]);
        $this->makeCash($idr, $actor, [
            'amount' => '3000000.00', 'amount_project_currency' => '3000000.00', 'transaction_date' => '2026-04-11',
        ]);
        $payableIdr = $this->makePayable($idr, '75.0000', '100000.00', 'IDR');
        $this->makeCash($idr, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
            'payable_id' => $payableIdr->id, 'allocation_amount' => '2500000.00', 'allocation_currency_code' => 'IDR',
            'amount' => '2500000.00', 'amount_project_currency' => '2500000.00', 'transaction_date' => '2026-04-12',
        ]);

        $invoiceUsd = $this->makeInvoice($usd, Invoice::STATUS_APPROVED, '80000.00', 'INV-USD', '2026-04-05', 'USD');
        $this->makeCash($usd, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT, 'invoice_id' => $invoiceUsd->id,
            'currency_code' => 'USD', 'allocation_amount' => '30000.00', 'allocation_currency_code' => 'USD',
            'amount' => '30000.00', 'amount_project_currency' => '30000.00', 'transaction_date' => '2026-04-10',
        ]);
        $this->makeCash($usd, $actor, [
            'currency_code' => 'USD',
            'amount' => '12000.00', 'amount_project_currency' => '12000.00', 'transaction_date' => '2026-04-11',
        ]);
        $payableUsd = $this->makePayable($usd, '10.0000', '5000.00', 'USD');
        $this->makeCash($usd, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
            'payable_id' => $payableUsd->id, 'currency_code' => 'USD',
            'allocation_amount' => '10000.00', 'allocation_currency_code' => 'USD',
            'amount' => '10000.00', 'amount_project_currency' => '10000.00', 'transaction_date' => '2026-04-12',
        ]);

        $summary = app(DashboardService::class)->summary($actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame(['IDR' => '100000000.00', 'USD' => '250000.00'], $summary['contract_value_by_currency']);
        $this->assertSame(['IDR' => '6000000.00', 'USD' => '50000.00'], $summary['receivable_by_currency']);
        $this->assertSame(['IDR' => '5000000.00', 'USD' => '40000.00'], $summary['payable_by_currency']);
        $this->assertSame(['IDR' => '7000000.00', 'USD' => '42000.00'], $summary['cash_in_current_month_by_currency']);
    }

    public function test_dashboard_scoped_to_actor_company_and_branch_lenient(): void
    {
        $company = Company::factory()->create(['code' => 'DSC']);
        $branchA = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherCompany = Company::factory()->create(['code' => 'DSX']);
        $actorB = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branchB->id]);
        $platform = User::factory()->create(['company_id' => null, 'branch_id' => null]);
        $this->useCompanyContext($actorB);

        $projectB = $this->makeProject($company, $branchB, 'PRJ-BBB');
        $projectNull = $this->makeProject($company, null, 'PRJ-NNN');
        $projectA = $this->makeProject($company, $branchA, 'PRJ-AAA');
        $projectOther = $this->makeProject($otherCompany, null, 'PRJ-OOO');
        $this->makeContract($projectB, '1000000.00', 'IDR', 'CTR-BBB');
        $this->makeContract($projectNull, '2000000.00', 'IDR', 'CTR-NNN');
        $this->makeContract($projectA, '3000000.00', 'IDR', 'CTR-AAA');
        $this->makeContract($projectOther, '4000000.00', 'IDR', 'CTR-OOO');

        $this->pendingApproval($company, $branchB, Invoice::class, 111, $actorB);
        $this->pendingApproval($company, null, Invoice::class, 222, $actorB);
        $this->pendingApproval($company, $branchA, Invoice::class, 333, $actorB);
        $this->pendingApproval($otherCompany, null, Invoice::class, 444, $actorB);

        $service = app(DashboardService::class);

        $scoped = $service->summary($actorB, new DateTimeImmutable('2026-04-30'));
        $this->assertSame(2, $scoped['active_project_count']);
        $this->assertSame(['IDR' => '3000000.00'], $scoped['contract_value_by_currency']);
        $this->assertSame(2, $scoped['pending_approval_count']);
        $this->assertSame(
            ['PRJ-BBB', 'PRJ-NNN'],
            array_column($service->attentionProjects($actorB, new DateTimeImmutable('2026-04-30')), 'project_code'),
        );

        $all = $service->summary($platform, new DateTimeImmutable('2026-04-30'));
        $this->assertSame(4, $all['active_project_count']);
        $this->assertSame(['IDR' => '10000000.00'], $all['contract_value_by_currency']);
        $this->assertSame(4, $all['pending_approval_count']);
        $this->assertSame(
            ['PRJ-AAA', 'PRJ-BBB', 'PRJ-NNN', 'PRJ-OOO'],
            array_column($service->attentionProjects($platform, new DateTimeImmutable('2026-04-30')), 'project_code'),
        );
    }

    public function test_attention_projects_propagates_exchange_rate_not_found_fail_closed(): void
    {
        // Ruling P5: EXCHANGE_RATE_NOT_FOUND dari BudgetActualService via
        // SCurveService dipropagasikan fail-closed oleh attentionProjects
        // (bukan ditelan menjadi nol/skip per proyek).
        [$company, $branch, $project, $actor] = $this->eurComponentProject();

        try {
            app(DashboardService::class)->attentionProjects($actor, new DateTimeImmutable('2026-04-30'));
            $this->fail('Harus melempar DomainException EXCHANGE_RATE_NOT_FOUND.');
        } catch (DomainException $e) {
            $this->assertSame('EXCHANGE_RATE_NOT_FOUND', $e->getMessage());
        }
    }

    public function test_attention_widget_surfaces_exchange_rate_error_instead_of_numbers(): void
    {
        // Ruling P5 lapis widget: kegagalan EXCHANGE_RATE_NOT_FOUND
        // tampil sebagai error permukaan baca, bukan tabel parsial.
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->eurComponentProject();
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(AttentionProjectsWidget::class)
            ->assertSee('EXCHANGE_RATE_NOT_FOUND')
            ->assertDontSee('PRJ-PE1');
    }

    public function test_widgets_can_view_requires_dashboard_permission(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DWG');
        $actor->givePermissionTo(['reports.dashboard.view']);

        $this->actingAs($actor);
        $this->assertTrue(DashboardStatsWidget::canView());
        $this->assertTrue(AttentionProjectsWidget::canView());

        $denied = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->actingAs($denied);
        $this->assertFalse(DashboardStatsWidget::canView());
        $this->assertFalse(AttentionProjectsWidget::canView());
    }

    public function test_stats_widget_renders_formatted_money_header_and_secondary_currency_chip(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DSW');
        $company->update(['name' => 'PT Dashboard Demo']);
        $actor->update(['name' => 'Direksi Demo']);
        $project = $this->makeProject($company, $branch, 'PRJ-DSW');
        $contract = $this->makeContract($project, '100000000.00', 'IDR', 'CTR-DSW');
        $sourceRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        ContractAmendment::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'contract_id' => $contract->id,
            'source_rab_revision_id' => $sourceRevision->id, 'rab_revision_id' => null,
            'change_amount' => '5000000.00', 'status' => ContractAmendment::STATUS_APPROVED,
        ]);
        $usdProject = $this->makeProject($company, $branch, 'PRJ-DUS', currency: 'USD');
        $this->makeContract($usdProject, '250000.00', 'USD', 'CTR-DUS');
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(DashboardStatsWidget::class)
            ->assertSee('Ringkasan Direksi')
            ->assertSee('Direksi Demo')
            ->assertSee('PT Dashboard Demo')
            ->assertSee(Carbon::now()->locale('id')->translatedFormat('l, d F Y'))
            ->assertSee(Carbon::now()->locale('id')->translatedFormat('F Y'))
            ->assertSee('Rp105.000.000')
            ->assertSee('USD 250.000')
            ->assertDontSee('105000000.00');
    }

    public function test_stats_widget_quick_actions_follow_permissions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DQA');
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(DashboardStatsWidget::class)
            ->assertDontSee('Tambah Proyek')
            ->assertDontSee('Laporan Harian')
            ->assertDontSee('Invoice');

        $maker = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $maker->givePermissionTo([
            'reports.dashboard.view', 'contract.projects.create',
            'field.daily-reports.create', 'finance.invoices.create',
        ]);
        $this->actingAs($maker);

        Livewire::test(DashboardStatsWidget::class)
            ->assertSee('Tambah Proyek')
            ->assertSee('Laporan Harian')
            ->assertSee('Invoice')
            ->assertSee('admin/projects/create')
            ->assertSee('admin/daily-reports/create')
            ->assertSee('admin/invoices/create');
    }

    public function test_attention_widget_renders_bar_badges_and_remaining_days(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DAW');
        $worst = $this->makeProject($company, $branch, 'PRJ-DAW', endDate: Carbon::now()->addDay()->toDateString());
        $revision = $this->scheduleProject($worst, $actor, '50.000000', '32.0000');
        $invoice = $this->makeInvoice($worst, Invoice::STATUS_PAID, '2000000.00', 'INV-DAW', '2026-04-10');
        $this->pendingApproval($company, $branch, Invoice::class, (int) $invoice->id, $actor);
        $this->pendingApproval($company, $branch, RabRevision::class, (int) $revision->id, $actor);
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(AttentionProjectsWidget::class)
            ->assertSee('Tertinggal 18%')
            ->assertSee('32%')
            ->assertSee('50%')
            ->assertSee('Hemat Rp10.000.000')
            ->assertSee('2 approval pending')
            ->assertDontSee('0 approval pending')
            ->assertSee('INV-DAW')
            ->assertSee('10/04/2026')
            ->assertSee('sisa 1 hari')
            ->assertDontSee('-18.0000');
    }

    public function test_attention_widget_renders_over_budget_and_overdue_labels(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DAO');
        $overdue = $this->makeProject($company, $branch, 'PRJ-DAO', endDate: Carbon::now()->subDay()->toDateString());
        $revision = $this->scheduleProject($overdue, $actor, '50.000000', '48.0000');
        $item = RabItem::query()->where('rab_revision_id', $revision->id)->firstOrFail();
        $this->makeCash($overdue, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'rab_item_id' => $item->id,
            'amount' => '20000000.00', 'amount_project_currency' => '20000000.00',
            'transaction_date' => '2026-04-15',
        ]);
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(AttentionProjectsWidget::class)
            ->assertSee('Over-budget Rp10.000.000')
            ->assertSee('Lewat 1 hari');
    }

    public function test_attention_widget_without_baseline_shows_no_bar_and_no_end_date_text(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $actor] = $this->companyWithBranch('DAB');
        $this->makeProject($company, $branch, 'PRJ-DAB');
        $actor->givePermissionTo(['reports.dashboard.view']);
        $this->actingAs($actor);

        Livewire::test(AttentionProjectsWidget::class)
            ->assertSee('Belum ada baseline RAB Approved')
            ->assertDontSee('Aktual')
            ->assertDontSee('Berakhir');
    }

    /**
     * Proyek Active dengan komponen StockMovement EUR tanpa rate
     * EUR->IDR: SCurveService/BudgetActualService melempar
     * EXCHANGE_RATE_NOT_FOUND (pin P5; pola SCurveTest).
     *
     * @return array{Company, Branch, Project, User}
     */
    private function eurComponentProject(): array
    {
        [$company, $branch, $actor] = $this->companyWithBranch('DPE');
        $project = $this->makeProject($company, $branch, 'PRJ-PE1');
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED, 'approved_by' => $actor->id,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'code' => 'EUR1', 'currency_code' => 'EUR',
            'volume' => '1.0000', 'unit_price' => '100.00',
        ]);
        $opname = OpnamePeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'number' => 'OPN-DPE01', 'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
            'status' => OpnamePeriod::STATUS_APPROVED,
        ]);
        $report = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'reported_by' => $actor->id, 'report_date' => '2026-03-12', 'status' => DailyReport::STATUS_DRAFT,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'daily_report_id' => $report->id, 'rab_item_id' => $item->id, 'opname_period_id' => $opname->id,
            'measured_by' => $actor->id, 'progress_date' => '2026-03-12',
            'period_volume' => '1.0000', 'status' => ProgressEntry::STATUS_APPROVED,
        ]);
        $this->stockMovementEur($company, $branch, $project, $item, $actor);

        return [$company, $branch, $project, $actor];
    }

    /**
     * Komponen EUR tanpa ExchangeRate EUR->IDR (pin P5; pola SCurveTest).
     */
    private function stockMovementEur(Company $company, Branch $branch, Project $project, RabItem $item, User $actor): void
    {
        StockMovement::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_item_id' => $item->id, 'type' => StockMovement::TYPE_OUT,
            'currency_code' => 'EUR', 'quantity' => '1.0000', 'unit_cost' => '100.0000',
            'movement_date' => '2026-03-12', 'created_by' => $actor->id,
        ]);
    }

    /**
     * @return array{Company, Branch, User}
     */
    private function companyWithBranch(string $code): array
    {
        $company = Company::factory()->create(['code' => $code]);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        return [$company, $branch, $actor];
    }

    private function makeProject(Company $company, ?Branch $branch, string $code, string $currency = 'IDR', string $status = Project::STATUS_ACTIVE, ?string $endDate = null): Project
    {
        return Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'code' => $code,
            'name' => 'Proyek '.$code,
            'currency_code' => $currency,
            'status' => $status,
            'end_date' => $endDate,
        ]);
    }

    private function makeContract(Project $project, string $value, string $currency, string $number): Contract
    {
        return Contract::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'number' => $number,
            'value' => $value,
            'currency_code' => $currency,
        ]);
    }

    private function makeInvoice(Project $project, string $status, string $netAmount, string $number, string $invoiceDate, string $currency = 'IDR'): Invoice
    {
        $contract = Contract::query()->where('project_id', $project->id)->first()
            ?? $this->makeContract($project, '100000000.00', $currency, 'CTR-'.$project->code);
        $opname = OpnamePeriod::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'number' => 'OPN-'.$number,
            'period_start' => '2026-01-01',
            'period_end' => '2026-04-30',
            'status' => OpnamePeriod::STATUS_APPROVED,
        ]);

        return Invoice::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'contract_id' => (int) $contract->id,
            'opname_period_id' => (int) $opname->id,
            'number' => $number,
            'status' => $status,
            'invoice_date' => $invoiceDate,
            'currency_code' => $currency,
            'net_amount' => $netAmount,
        ]);
    }

    private function makePayable(Project $project, string $quantity, string $unitPrice, string $currency = 'IDR', string $status = Payable::STATUS_OPEN): Payable
    {
        $po = PurchaseOrder::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'currency_code' => $currency,
        ]);
        $line = PurchaseOrderLine::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'purchase_order_id' => (int) $po->id,
        ]);

        return Payable::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'purchase_order_id' => (int) $po->id,
            'purchase_order_line_id' => (int) $line->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'currency_code' => $currency,
            'status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCash(Project $project, User $actor, array $overrides = []): FinancialTransaction
    {
        return FinancialTransaction::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'direction' => FinancialTransaction::DIRECTION_IN,
            'category' => FinancialTransaction::CATEGORY_OTHER_INCOME,
            'transaction_date' => '2026-04-10',
            'amount' => '1000000.00',
            'currency_code' => (string) $project->currency_code,
            'amount_project_currency' => '1000000.00',
            'recorded_by' => (int) $actor->id,
        ], $overrides));
    }

    private function pendingApproval(Company $company, ?Branch $branch, string $subjectType, int $subjectId, User $submittedBy, string $status = ApprovalRequest::STATUS_PENDING): ApprovalRequest
    {
        return ApprovalRequest::create([
            'company_id' => (int) $company->id,
            'branch_id' => $branch?->id !== null ? (int) $branch->id : null,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_key' => 'dashboard_test',
            'submitted_by' => (int) $submittedBy->id,
            'status' => $status,
            'submitted_at' => '2026-04-10 09:00:00',
        ]);
    }

    /**
     * Satu item (vol 100, bobot 100) + satu titik rencana 2026-04-30
     * kumulatif $plannedCumulative + entry Approved $actualVolume pada
     * opname berakhir 2026-04-30 -> varian jadwal = volume - rencana.
     */
    private function scheduleProject(Project $project, User $actor, string $plannedCumulative, string $actualVolume): RabRevision
    {
        $revision = RabRevision::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_by' => (int) $actor->id,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
        $item = RabItem::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'code' => 'A001',
            'currency_code' => (string) $project->currency_code,
            'volume' => '100.0000',
            'unit_price' => '100000.00',
            'weight_percent' => '100.0000',
        ]);
        $opname = OpnamePeriod::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'number' => 'OPN-'.$project->code.'-SCH',
            'period_start' => '2026-04-01',
            'period_end' => '2026-04-30',
            'status' => OpnamePeriod::STATUS_APPROVED,
        ]);
        $report = DailyReport::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'reported_by' => (int) $actor->id,
            'report_date' => '2026-04-15',
            'status' => DailyReport::STATUS_DRAFT,
        ]);
        ProgressEntry::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'daily_report_id' => (int) $report->id,
            'rab_item_id' => (int) $item->id,
            'opname_period_id' => (int) $opname->id,
            'measured_by' => (int) $actor->id,
            'progress_date' => '2026-04-15',
            'period_volume' => $actualVolume,
            'status' => ProgressEntry::STATUS_APPROVED,
        ]);
        ScheduleCurvePoint::create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'curve_date' => '2026-04-30',
            'daily_weight_percent' => $plannedCumulative,
            'cumulative_weight_percent' => $plannedCumulative,
        ]);

        return $revision;
    }

    /**
     * Gabungan manual hasil service pemilik (pembanding pin brief):
     * bcadd per mata uang, key terurut.
     *
     * @param  list<array<string, string>>  $partials
     * @return array<string, string>
     */
    private function mergeOwnerTotals(array $partials): array
    {
        $merged = [];

        foreach ($partials as $partial) {
            foreach ($partial as $currency => $amount) {
                $merged[$currency] = bcadd($merged[$currency] ?? '0.00', (string) $amount, 2);
            }
        }

        ksort($merged);

        return $merged;
    }
}

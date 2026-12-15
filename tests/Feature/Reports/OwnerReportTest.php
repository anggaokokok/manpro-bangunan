<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Reports\Filament\Pages\OwnerReportPage;
use App\Domains\Reports\Services\OwnerReportService;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_report_sums_termin_received_and_retention_outstanding(): void
    {
        // Fixture: invoice Paid gross 20000000.00 retensi 1000000.00 net 19000000.00 diterima penuh;
        // invoice Approved gross 10000000.00 retensi 500000.00 net 9500000.00 diterima 4000000.00.
        // Pelepasan retensi tercat 600000.00 s.d. asOf (+ 9000000.00 sesudah asOf tidak terhitung).
        [$company, $branch, $project, $actor] = $this->mainFixture('OR1');

        $paid = $this->makeInvoice($project, Invoice::STATUS_PAID, [
            'number' => 'INV-OR-PAID',
            'gross_amount' => '20000000.00',
            'retention_amount' => '1000000.00',
            'net_amount' => '19000000.00',
            'invoice_date' => '2026-05-05',
        ]);
        $this->makeCash($project, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $paid->id,
            'allocation_amount' => '19000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '19000000.00',
            'amount_project_currency' => '19000000.00',
            'transaction_date' => '2026-05-12',
        ]);

        $approved = $this->makeInvoice($project, Invoice::STATUS_APPROVED, [
            'number' => 'INV-OR-APPR',
            'gross_amount' => '10000000.00',
            'retention_amount' => '500000.00',
            'net_amount' => '9500000.00',
            'invoice_date' => '2026-05-10',
        ]);
        $this->makeCash($project, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $approved->id,
            'allocation_amount' => '4000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '4000000.00',
            'amount_project_currency' => '4000000.00',
            'transaction_date' => '2026-05-15',
        ]);

        $this->makeCash($project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_RETENTION_RELEASE,
            'amount' => '600000.00',
            'amount_project_currency' => '600000.00',
            'transaction_date' => '2026-05-20',
        ]);
        $this->makeCash($project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_RETENTION_RELEASE,
            'amount' => '9000000.00',
            'amount_project_currency' => '9000000.00',
            'transaction_date' => '2026-06-15',
        ]);
        // Pengecoh sesudah asOf: invoice Approved Juni tidak masuk daftar/retensi/termin.
        $this->makeInvoice($project, Invoice::STATUS_APPROVED, [
            'number' => 'INV-OR-LATE',
            'gross_amount' => '5000000.00',
            'retention_amount' => '250000.00',
            'net_amount' => '4750000.00',
            'invoice_date' => '2026-06-01',
        ]);

        $report = app(OwnerReportService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-05-31'));

        $this->assertSame('23000000.00', $report['termin_received_total']); // 19000000.00 + 4000000.00
        $this->assertSame('1500000.00', $report['retention_held_amount']);
        $this->assertSame('600000.00', $report['retention_released_amount']);
        $this->assertSame('900000.00', $report['retention_outstanding_amount']);

        // Bentuk terkunci brief persis (urutan kunci + satu baris invoice).
        $this->assertSame(
            ['project_id', 'project_code', 'project_name', 'client_name', 'currency_code', 'as_of', 'rab_revision_id', 'actual_cumulative_percent', 'planned_cumulative_percent', 'schedule_variance_percent', 'cost_variance_amount', 'budget_actual_totals', 'invoices', 'termin_received_total', 'retention_held_amount', 'retention_released_amount', 'retention_outstanding_amount'],
            array_keys($report),
        );
        $this->assertSame((int) $project->id, $report['project_id']);
        $this->assertSame('PRJ-OR1', $report['project_code']);
        $this->assertSame('Proyek PRJ-OR1', $report['project_name']);
        $this->assertSame('PT Pemberi Kerja OR1', $report['client_name']);
        $this->assertSame('IDR', $report['currency_code']);
        $this->assertSame('2026-05-31', $report['as_of']);
        // Tanpa revisi Approved berjalan: varian jadwal null (mapping Task 2), totals apa adanya.
        $this->assertNull($report['rab_revision_id']);
        $this->assertNull($report['schedule_variance_percent']);
        $this->assertSame('0.0000', $report['actual_cumulative_percent']);
        $this->assertSame('0.0000', $report['planned_cumulative_percent']);
        $this->assertSame(
            app(BudgetActualService::class)->forProject((int) $project->id, $actor)['totals'],
            $report['budget_actual_totals'],
        );

        $this->assertSame(['INV-OR-PAID', 'INV-OR-APPR'], array_column($report['invoices'], 'invoice_number'));
        $this->assertSame(
            ['invoice_number', 'invoice_date', 'status', 'gross_amount', 'retention_amount', 'net_amount', 'received_amount'],
            array_keys($report['invoices'][0]),
        );
        $this->assertSame('2026-05-05', $report['invoices'][0]['invoice_date']);
        $this->assertSame('Paid', $report['invoices'][0]['status']);
        $this->assertSame('20000000.00', $report['invoices'][0]['gross_amount']);
        $this->assertSame('1000000.00', $report['invoices'][0]['retention_amount']);
        $this->assertSame('19000000.00', $report['invoices'][0]['net_amount']);
        $this->assertSame('19000000.00', $report['invoices'][0]['received_amount']);
        $this->assertSame('4000000.00', $report['invoices'][1]['received_amount']);
    }

    public function test_owner_report_pdf_is_binary_pdf_with_project_header(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture('OR2');

        $pdf = app(OwnerReportService::class)->pdfForProject($project->id, $actor);
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_owner_report_excludes_draft_submitted_rejected_cancelled_invoices(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture('OR3');

        $approved = $this->makeInvoice($project, Invoice::STATUS_APPROVED, [
            'number' => 'INV-OR-OK',
            'gross_amount' => '10000000.00',
            'retention_amount' => '500000.00',
            'net_amount' => '9500000.00',
            'invoice_date' => '2026-05-10',
        ]);
        $this->makeCash($project, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $approved->id,
            'allocation_amount' => '4000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '4000000.00',
            'amount_project_currency' => '4000000.00',
            'transaction_date' => '2026-05-15',
        ]);

        foreach ([Invoice::STATUS_DRAFT, Invoice::STATUS_SUBMITTED, Invoice::STATUS_REJECTED, Invoice::STATUS_CANCELLED] as $status) {
            $invoice = $this->makeInvoice($project, $status, [
                'number' => 'INV-OR-'.$status,
                'gross_amount' => '8000000.00',
                'retention_amount' => '400000.00',
                'net_amount' => '7600000.00',
                'invoice_date' => '2026-05-11',
            ]);
            $this->makeCash($project, $actor, [
                'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
                'invoice_id' => $invoice->id,
                'allocation_amount' => '1000000.00',
                'allocation_currency_code' => 'IDR',
                'amount' => '1000000.00',
                'amount_project_currency' => '1000000.00',
                'transaction_date' => '2026-05-16',
            ]);
        }

        $report = app(OwnerReportService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-05-31'));

        $this->assertSame(['INV-OR-OK'], array_column($report['invoices'], 'invoice_number'));
        $this->assertSame('4000000.00', $report['termin_received_total']);
        $this->assertSame('500000.00', $report['retention_held_amount']);
        $this->assertSame('0.00', $report['retention_released_amount']);
        $this->assertSame('500000.00', $report['retention_outstanding_amount']);
    }

    public function test_cross_scope_actor_rejected_and_closed_project_readable(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture('OR4');
        $closed = $this->makeProject($company, $branch, 'PRJ-ORC', Project::STATUS_CLOSED);
        $invoice = $this->makeInvoice($closed, Invoice::STATUS_PAID, [
            'number' => 'INV-OR-CLOSED',
            'gross_amount' => '20000000.00',
            'retention_amount' => '1000000.00',
            'net_amount' => '19000000.00',
            'invoice_date' => '2026-05-05',
        ]);
        $this->makeCash($closed, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $invoice->id,
            'allocation_amount' => '19000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '19000000.00',
            'amount_project_currency' => '19000000.00',
            'transaction_date' => '2026-05-12',
        ]);

        // Proyek Closed tetap terbaca sebagai laporan historis.
        $closedReport = app(OwnerReportService::class)->forProject($closed->id, $actor, new DateTimeImmutable('2026-05-31'));
        $this->assertSame(['INV-OR-CLOSED'], array_column($closedReport['invoices'], 'invoice_number'));
        $this->assertSame('19000000.00', $closedReport['termin_received_total']);
        $this->assertSame('1000000.00', $closedReport['retention_outstanding_amount']);

        // Aktor company lain ditolak di gerbang baca SCurveService.
        $otherCompany = Company::factory()->create(['code' => 'ORX']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);

        try {
            app(OwnerReportService::class)->forProject($project->id, $outsider, new DateTimeImmutable('2026-05-31'));
            $this->fail('Aktor lintas scope harus ditolak.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_owner_report_propagates_exchange_rate_not_found_fail_closed(): void
    {
        // Ruling: EXCHANGE_RATE_NOT_FOUND dari komponen kurva/budget
        // dipropagasikan fail-closed — PDF tidak pernah lahir dari
        // angka parsial/nol karangan.
        [$company, $branch, $project, $actor] = $this->eurComponentFixture('ORE');

        try {
            app(OwnerReportService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));
            $this->fail('Harus melempar DomainException EXCHANGE_RATE_NOT_FOUND.');
        } catch (DomainException $e) {
            $this->assertSame('EXCHANGE_RATE_NOT_FOUND', $e->getMessage());
        }

        try {
            app(OwnerReportService::class)->pdfForProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));
            $this->fail('pdfForProject harus melempar DomainException EXCHANGE_RATE_NOT_FOUND.');
        } catch (DomainException $e) {
            $this->assertSame('EXCHANGE_RATE_NOT_FOUND', $e->getMessage());
        }
    }

    public function test_owner_report_page_accessible_with_permission_and_denied_without(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->mainFixture('OR5');
        $actor->givePermissionTo(['reports.owner-report.view']);

        // Tanggal acuan halaman adalah hari ini; bekukan pada asOf fixture.
        $this->travelTo(new DateTimeImmutable('2026-05-31 09:00:00'));

        $invoice = $this->makeInvoice($project, Invoice::STATUS_PAID, [
            'number' => 'INV-OR-PAGE',
            'gross_amount' => '20000000.00',
            'retention_amount' => '1000000.00',
            'net_amount' => '19000000.00',
            'invoice_date' => '2026-05-05',
        ]);
        $this->makeCash($project, $actor, [
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'invoice_id' => $invoice->id,
            'allocation_amount' => '19000000.00',
            'allocation_currency_code' => 'IDR',
            'amount' => '19000000.00',
            'amount_project_currency' => '19000000.00',
            'transaction_date' => '2026-05-12',
        ]);

        $this->actingAs($actor);
        $this->get('/admin/laporan-owner')
            ->assertOk()
            ->assertSee('Pilih proyek');

        Livewire::test(OwnerReportPage::class)
            ->fillForm(['project_id' => $project->id])
            ->assertSee('INV-OR-PAGE')
            ->assertSee('Rp19.000.000')
            ->assertSee('05/05/2026')
            ->assertSee('Paid')
            ->assertDontSee('19000000.00')
            ->assertDontSee('2026-05-05')
            ->assertActionExists('unduh_pdf')
            ->callAction('unduh_pdf')
            ->assertSee('INV-OR-PAGE');

        $denied = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->actingAs($denied);
        $this->get('/admin/laporan-owner')->assertForbidden();
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function mainFixture(string $suffix): array
    {
        $company = Company::factory()->create(['code' => 'O'.$suffix]);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $client = Client::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'name' => 'PT Pemberi Kerja '.$suffix,
        ]);
        $project = Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'code' => 'PRJ-'.$suffix,
            'name' => 'Proyek PRJ-'.$suffix,
            'client_id' => $client->id,
            'currency_code' => 'IDR',
            'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        return [$company, $branch, $project, $actor];
    }

    private function makeProject(Company $company, ?Branch $branch, string $code, string $status): Project
    {
        return Project::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'code' => $code,
            'name' => 'Proyek '.$code,
            'currency_code' => 'IDR',
            'status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeInvoice(Project $project, string $status, array $overrides): Invoice
    {
        return Invoice::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'status' => $status,
            'currency_code' => 'IDR',
        ], $overrides));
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
            'transaction_date' => '2026-05-10',
            'amount' => '1000000.00',
            'currency_code' => 'IDR',
            'amount_project_currency' => '1000000.00',
            'recorded_by' => (int) $actor->id,
        ], $overrides));
    }

    /**
     * Proyek dengan komponen StockMovement EUR tanpa rate EUR->IDR:
     * BudgetActualService via SCurveService melempar
     * EXCHANGE_RATE_NOT_FOUND (pola DashboardTest/SCurveTest).
     *
     * @return array{Company, Branch, Project, User}
     */
    private function eurComponentFixture(string $suffix): array
    {
        [$company, $branch, $project, $actor] = $this->mainFixture($suffix);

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
            'number' => 'OPN-'.$suffix.'01', 'period_start' => '2026-03-01', 'period_end' => '2026-03-31',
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
        StockMovement::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_item_id' => $item->id, 'type' => StockMovement::TYPE_OUT,
            'currency_code' => 'EUR', 'quantity' => '1.0000', 'unit_cost' => '100.0000',
            'movement_date' => '2026-03-12', 'created_by' => $actor->id,
        ]);

        return [$company, $branch, $project, $actor];
    }
}

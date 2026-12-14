<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Reports\Services\DashboardService;
use App\Domains\Reports\Services\SCurveService;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Bukti performa Task 10 (ruling Oscar P-1 atas brief): batas total
 * absolut ≤12 untuk SCurveService::forProject TIDAK dipakai apa
 * adanya karena BudgetActualService existing menjalankan ≥4 query
 * komponen per item. Yang ter-pin: (i) query KHUSUS kurva baru
 * (fetch kurva rencana + agregasi entry Approved) konstan = 1
 * masing-masing terhadap jumlah item/proyek; (ii) total query
 * forProject terukur-as-implemented ≤ rumus 8 + 4×item ditambah
 * margin 4 (tercatat di laporan task); DashboardService::summary
 * ≤ 30 query (angka brief, agregat berkelompok). Fixture 3 proyek
 * × 10 item kurva + termin/payable per proyek.
 */
class ReportQueryCountTest extends TestCase
{
    use RefreshDatabase;

    public function test_scurve_and_dashboard_query_counts_are_bounded(): void
    {
        [$projects, $actor] = $this->threeProjectFixture();

        foreach ($projects as $project) {
            $counts = $this->curveQueryCounts($project, $actor);

            $this->assertSame(1, $counts['schedule_curve_points'], 'Fetch kurva rencana harus tepat 1 query.');
            $this->assertSame(1, $counts['progress_entries'], 'Agregasi entry Approved harus tepat 1 query.');
            $this->assertLessThanOrEqual(
                8 + 4 * 10 + 4,
                $counts['total'],
                "Total query forProject (10 item) terukur {$counts['total']}, melampaui rumus 8+4xitem+margin4.",
            );
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            app(DashboardService::class)->summary($actor, new DateTimeImmutable('2026-04-30'));
            $dashboardTotal = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        $this->assertLessThanOrEqual(30, $dashboardTotal, "Total query dashboard terukur {$dashboardTotal}, melampaui batas brief 30.");
    }

    public function test_reporting_indexes_exist_with_locked_columns(): void
    {
        // Migrasi add_reporting_indexes (brief Task 10): hanya tiga
        // indeks bernama berikut — tidak ada indeks spekulatif lain.
        $expected = [
            'progress_entries' => [
                'progress_entries_rab_item_status_opname_idx' => ['rab_item_id', 'status', 'opname_period_id'],
            ],
            'approval_requests' => [
                'approval_requests_status_submitted_idx' => ['status', 'submitted_at'],
            ],
            'contract_guarantees' => [
                'contract_guarantees_expires_on_idx' => ['expires_on'],
            ],
        ];

        foreach ($expected as $table => $indexes) {
            $actual = [];

            foreach (Schema::getIndexes($table) as $index) {
                $actual[(string) $index['name']] = $index['columns'];
            }

            foreach ($indexes as $name => $columns) {
                $this->assertArrayHasKey($name, $actual, "Indeks {$name} pada {$table} tidak ada.");
                $this->assertSame($columns, $actual[$name], "Kolom indeks {$name} tidak persis.");
            }
        }
    }

    /**
     * @return array{schedule_curve_points: int, progress_entries: int, total: int}
     */
    private function curveQueryCounts(Project $project, User $actor): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $counts = ['schedule_curve_points' => 0, 'progress_entries' => 0, 'total' => count($log)];

        foreach ($log as $entry) {
            foreach (['schedule_curve_points', 'progress_entries'] as $table) {
                if (str_contains((string) $entry['query'], $table)) {
                    $counts[$table]++;
                }
            }
        }

        return $counts;
    }

    /**
     * Tiga proyek aktif satu company: masing-masing revisi Approved
     * berjalan 10 item + 1 entry Approved per item + titik rencana,
     * termin Approved + kas termin, dan payable Open.
     *
     * @return array{list<Project>, User}
     */
    private function threeProjectFixture(): array
    {
        $company = Company::factory()->create(['code' => 'RQC']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        $projects = [];

        foreach (['RQC001', 'RQC002', 'RQC003'] as $code) {
            $project = Project::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => $code,
                'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
            ]);
            $projects[] = $project;

            $revision = RabRevision::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'status' => RabRevision::STATUS_APPROVED, 'approved_by' => $actor->id,
                'approved_at' => '2026-03-01 09:00:00',
            ]);
            $opname = OpnamePeriod::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'number' => 'OPN-'.$code, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31',
                'status' => OpnamePeriod::STATUS_APPROVED,
            ]);
            $report = DailyReport::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'reported_by' => $actor->id, 'report_date' => '2026-03-15', 'status' => DailyReport::STATUS_DRAFT,
            ]);

            for ($i = 1; $i <= 10; $i++) {
                $item = RabItem::factory()->create([
                    'company_id' => $company->id, 'branch_id' => $branch->id,
                    'project_id' => $project->id, 'rab_revision_id' => $revision->id,
                    'currency_code' => 'IDR', 'code' => sprintf('I%03d', $i),
                    'volume' => '100.0000', 'unit_price' => '100000.00', 'weight_percent' => '10.0000',
                ]);
                ProgressEntry::factory()->create([
                    'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                    'daily_report_id' => $report->id, 'rab_item_id' => $item->id,
                    'opname_period_id' => $opname->id, 'measured_by' => $actor->id,
                    'progress_date' => '2026-03-15', 'period_volume' => '10.0000',
                    'status' => ProgressEntry::STATUS_APPROVED,
                ]);
            }

            ScheduleCurvePoint::create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'rab_revision_id' => $revision->id, 'curve_date' => '2026-03-31',
                'daily_weight_percent' => '10.000000', 'cumulative_weight_percent' => '10.000000',
            ]);

            $contract = Contract::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'number' => 'CTR-'.$code, 'value' => '100000000.00', 'currency_code' => 'IDR',
            ]);
            $invoice = Invoice::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'contract_id' => $contract->id, 'opname_period_id' => $opname->id, 'number' => 'INV-'.$code,
                'status' => Invoice::STATUS_APPROVED, 'invoice_date' => '2026-04-05',
                'currency_code' => 'IDR', 'net_amount' => '10000000.00',
            ]);
            FinancialTransaction::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'direction' => FinancialTransaction::DIRECTION_IN,
                'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
                'invoice_id' => $invoice->id, 'allocation_amount' => '4000000.00',
                'allocation_currency_code' => 'IDR', 'transaction_date' => '2026-04-10',
                'amount' => '4000000.00', 'amount_project_currency' => '4000000.00',
                'currency_code' => 'IDR', 'recorded_by' => $actor->id,
            ]);

            $po = PurchaseOrder::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'currency_code' => 'IDR',
            ]);
            $line = PurchaseOrderLine::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'purchase_order_id' => $po->id,
            ]);
            Payable::factory()->create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'purchase_order_id' => $po->id, 'purchase_order_line_id' => $line->id,
                'quantity' => '75.0000', 'unit_price' => '100000.00', 'currency_code' => 'IDR',
                'status' => Payable::STATUS_OPEN,
            ]);
        }

        return [$projects, $actor];
    }
}

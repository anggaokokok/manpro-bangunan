<?php

namespace Tests\Feature\Platform;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Reports\Services\DashboardService;
use App\Domains\Reports\Services\OwnerReportService;
use App\Domains\Reports\Services\SCurveService;
use Database\Seeders\DemoDataSeeder;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Kontrak DemoDataSeeder: tiga proyek Active berjalan dengan
 * kontrak/revisi/kurva koheren, dashboard/SCurve/owner terbaca,
 * idempoten pada run kedua, guard production, dan tabel kunci
 * modul terisi.
 */
class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
    }

    public function test_seeder_creates_three_active_projects_each_with_contract_and_approved_revision(): void
    {
        $this->seed(DemoDataSeeder::class);
        $actor = $this->demoActor();
        $this->useCompanyContext($actor);

        $active = Project::query()->where('status', Project::STATUS_ACTIVE)->where('code', 'like', 'DEMO-%')->get();
        $this->assertGreaterThanOrEqual(3, $active->count());
        foreach (['DEMO-001', 'DEMO-002', 'DEMO-003'] as $code) {
            $project = $active->firstWhere('code', $code);
            $this->assertNotNull($project, "Proyek {$code} harus Active.");

            $contract = Contract::query()->where('project_id', $project->id)->firstOrFail();
            $this->assertSame('IDR', $contract->currency_code);
            $this->assertSame(1, bccomp($contract->currentValue(), '0', 2), "Kontrak {$code} harus bernilai positif.");

            $budget = app(BudgetActualService::class)->forProject((int) $project->id, $actor);
            $this->assertNotNull($budget['rab_revision_id'], "Revisi Approved berjalan {$code} harus ada.");

            $weight = '0.0000';
            foreach (RabItem::query()->where('rab_revision_id', $budget['rab_revision_id'])->get() as $item) {
                $weight = bcadd($weight, (string) $item->weight_percent, 4);
            }
            $this->assertSame('100.0000', $weight);
        }

        $onTrack = app(SCurveService::class)->forProject((int) $this->project('DEMO-001')->id, $actor, new DateTimeImmutable('today'));
        $late = app(SCurveService::class)->forProject((int) $this->project('DEMO-002')->id, $actor, new DateTimeImmutable('today'));
        $this->assertNotEmpty($onTrack['planned']);
        $this->assertNotEmpty($late['planned']);
        $this->assertGreaterThanOrEqual(0, bccomp($onTrack['deviation']['schedule_variance_percent'], '-2.0000', 4));
        $this->assertLessThanOrEqual(0, bccomp($late['deviation']['schedule_variance_percent'], '-15.0000', 4));

        $qc = User::query()->where('email', 'qc@manpro.local')->firstOrFail();
        $pm = User::query()->where('email', 'pm@manpro.local')->firstOrFail();
        $this->assertTrue($qc->hasDirectPermission('quality.inspections.create'));
        $this->assertTrue($pm->hasDirectPermission('reports.dashboard.view'));
    }

    public function test_dashboard_scurve_and_owner_report_are_readable(): void
    {
        $this->seed(DemoDataSeeder::class);
        $actor = $this->demoActor();
        $this->useCompanyContext($actor);
        $asOf = new DateTimeImmutable('today');

        $summary = app(DashboardService::class)->summary($actor, $asOf);
        $this->assertGreaterThanOrEqual(3, $summary['active_project_count']);
        $this->assertGreaterThanOrEqual(1, $summary['pending_approval_count']);
        $this->assertArrayHasKey('IDR', $summary['receivable_by_currency']);
        $this->assertSame(1, bccomp($summary['receivable_by_currency']['IDR'], '0', 2));
        $this->assertArrayHasKey('IDR', $summary['payable_by_currency']);
        $this->assertSame(1, bccomp($summary['payable_by_currency']['IDR'], '0', 2));

        $attention = app(DashboardService::class)->attentionProjects($actor, $asOf);
        $this->assertNotEmpty($attention);
        $this->assertSame('DEMO-002', $attention[0]['project_code']);

        $owner = app(OwnerReportService::class)->forProject((int) $this->project('DEMO-001')->id, $actor, $asOf);
        $this->assertSame(1, bccomp($owner['termin_received_total'], '0', 2));
        $this->assertSame(1, bccomp($owner['retention_held_amount'], $owner['retention_released_amount'], 2));
        $this->assertGreaterThanOrEqual(0, bccomp($owner['retention_released_amount'], '0', 2));

        $curve = app(SCurveService::class)->forProject((int) $this->project('DEMO-001')->id, $actor, $asOf);
        $this->assertMatchesRegularExpression('/^-?\d+\.\d{4}$/', $curve['deviation']['schedule_variance_percent']);

        $closed = app(OwnerReportService::class)->forProject((int) $this->project('DEMO-004')->id, $actor, $asOf);
        $this->assertSame('0.00', $closed['retention_outstanding_amount']);
        $this->assertSame($closed['retention_held_amount'], $closed['retention_released_amount']);
    }

    public function test_seeder_is_idempotent_on_second_run(): void
    {
        $tables = [
            'users', 'projects', 'contracts', 'rab_revisions', 'rab_items',
            'schedule_curve_points', 'opname_periods', 'progress_entries',
            'invoices', 'financial_transactions',
        ];

        $this->seed(DemoDataSeeder::class);
        $before = $this->tableCounts($tables);

        $this->seed(DemoDataSeeder::class);
        $after = $this->tableCounts($tables);

        foreach ($tables as $table) {
            $this->assertSame($before[$table], $after[$table], "Tabel {$table} berubah pada run kedua.");
        }
    }

    public function test_seeder_throws_in_production_and_creates_no_demo_project(): void
    {
        app()->detectEnvironment(static fn (): string => 'production');

        try {
            // Langsung panggil run(): lapisan artisan db:seed di
            // production meminta konfirmasi interaktif sebelum
            // seeder berjalan, sehingga guard seeder harus
            // dibuktikan pada run() itu sendiri.
            (new DemoDataSeeder)->run();
            $this->fail('DemoDataSeeder harus melempar RuntimeException di production.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('production', $e->getMessage());
        }

        $this->assertSame(0, DB::table('projects')->where('code', 'like', 'DEMO-%')->count());
    }

    public function test_key_tables_are_populated(): void
    {
        $this->seed(DemoDataSeeder::class);

        foreach (['materials', 'purchase_orders', 'goods_receipts', 'attendances', 'quality_inspections', 'non_conformances', 'tenders', 'document_attachments'] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), "Tabel {$table} harus terisi.");
        }
        $this->assertGreaterThan(0, DB::table('stock_movements')->where('type', 'in')->count());
        $this->assertGreaterThan(0, DB::table('stock_movements')->where('type', 'out')->count());
        $this->assertGreaterThan(0, Payable::query()->where('status', Payable::STATUS_OPEN)->count());
        $this->assertGreaterThan(0, Invoice::query()->whereIn('status', [Invoice::STATUS_PAID, Invoice::STATUS_APPROVED])->count());
        $this->assertGreaterThan(0, FinancialTransaction::query()->where('category', FinancialTransaction::CATEGORY_TERMIN_RECEIPT)->count());
        $this->assertGreaterThan(0, ApprovalRequest::query()->where('status', ApprovalRequest::STATUS_PENDING)->count());
    }

    private function demoActor(): User
    {
        return User::query()->where('email', 'direksi@manpro.local')->firstOrFail();
    }

    private function project(string $code): Project
    {
        return Project::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function tableCounts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}

<?php

namespace Tests\Feature\Reports;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Reports\Filament\Pages\SCurvePage;
use App\Domains\Reports\Services\SCurveService;
use Database\Seeders\RolesPermissionsSeeder;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SCurveTest extends TestCase
{
    use RefreshDatabase;

    public function test_actual_curve_counts_only_approved_entries_of_current_revision_at_as_of(): void
    {
        // Review Focus 2. Revisi Approved berjalan: Item A volume 100.0000, bobot 40.0000;
        // Item B volume 100.0000, bobot 60.0000 (amount fixture menghasilkan bobot itu via recalculate).
        // Opname 1 (period_end 2026-03-31) Approved: A 50.0000 -> fisik A 50.0000% -> kontribusi 20.0000.
        // Opname 2 (period_end 2026-04-30) Approved: B 20.0000 -> kontribusi 12.0000; kumulatif April = 32.0000.
        // Entry Draft A 50.0000 dan entry Approved revisi Superseded A 100.0000 TIDAK terhitung.
        [$company, $branch, $project, $actor] = $this->mainFixture();

        $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame('32.0000', $result['deviation']['actual_cumulative_percent']);
        $this->assertSame(['2026-03-31', '2026-04-30'], array_column($result['actual'], 'curve_date'));
        $this->assertSame(['20.0000', '32.0000'], array_column($result['actual'], 'cumulative_weight_percent'));
        $this->assertSame('2026-04-30', $result['as_of']);
        $this->assertSame('2026-04-30', $result['deviation']['as_of']);
    }

    public function test_cost_variance_matches_budget_actual_totals(): void
    {
        // Review Focus 1: cost_variance_amount deviasi HARUS sama persis dengan
        // BudgetActualService::forProject()['totals']['variance_amount'] pada fixture yang sama.
        [$company, $branch, $project, $actor] = $this->mainFixture();

        $deviation = app(SCurveService::class)->forProject($project->id, $actor);
        $budgetActual = app(BudgetActualService::class)->forProject($project->id, $actor);

        $this->assertSame($budgetActual['totals']['variance_amount'], $deviation['deviation']['cost_variance_amount']);
        $this->assertSame($budgetActual['currency_code'], $deviation['currency_code']);
        $this->assertSame($budgetActual['rab_revision_id'], $deviation['rab_revision_id']);
    }

    public function test_schedule_variance_is_actual_minus_planned_at_as_of(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture();

        // Kurva rencana snapshot pada 2026-04-30 kumulatif 50.000000.
        $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame('50.0000', $result['deviation']['planned_cumulative_percent']);
        $this->assertSame('32.0000', $result['deviation']['actual_cumulative_percent']);
        $this->assertSame('-18.0000', $result['deviation']['schedule_variance_percent']);

        // Titik rencana dibaca apa adanya dari snapshot (skala 6).
        $this->assertSame('2026-04-30', $result['planned'][2]['curve_date']);
        $this->assertSame('25.000000', $result['planned'][2]['daily_weight_percent']);
        $this->assertSame('50.000000', $result['planned'][2]['cumulative_weight_percent']);
    }

    public function test_for_project_without_approved_revision_returns_empty_curves_and_zero_deviation(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        // Hanya revisi Draft (belum ada Approved berjalan).
        RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);

        $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));

        $this->assertSame((int) $project->id, $result['project_id']);
        $this->assertSame('IDR', $result['currency_code']);
        $this->assertNull($result['rab_revision_id']);
        $this->assertSame([], $result['planned']);
        $this->assertSame([], $result['actual']);
        $this->assertSame([
            'as_of' => '2026-04-30',
            'planned_cumulative_percent' => '0.0000',
            'actual_cumulative_percent' => '0.0000',
            'schedule_variance_percent' => '0.0000',
            'cost_variance_amount' => '0.00',
        ], $result['deviation']);
    }

    public function test_as_of_before_first_actual_point_has_zero_actual(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture();

        // Acuan 2026-03-01: titik aktual pertama (2026-03-31) belum
        // tercapai -> actual '0.0000', walau planned sudah berjalan
        // (titik rencana 2026-02-28 kumulatif 10.000000).
        $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-03-01'));

        $this->assertSame([], $result['actual']);
        $this->assertSame('0.0000', $result['deviation']['actual_cumulative_percent']);
        $this->assertSame('10.0000', $result['deviation']['planned_cumulative_percent']);
        $this->assertSame('-10.0000', $result['deviation']['schedule_variance_percent']);
    }

    public function test_points_after_as_of_are_excluded_from_actual_curve(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture();

        // Acuan akhir Maret: kontribusi April (B) belum terhitung.
        $result = app(SCurveService::class)->forProject($project->id, $actor, new DateTimeImmutable('2026-03-31'));

        $this->assertSame(['2026-03-31'], array_column($result['actual'], 'curve_date'));
        $this->assertSame('20.0000', $result['deviation']['actual_cumulative_percent']);
        $this->assertSame('25.0000', $result['deviation']['planned_cumulative_percent']);
        $this->assertSame('-5.0000', $result['deviation']['schedule_variance_percent']);
    }

    public function test_closed_project_readable_and_out_of_scope_actor_rejected(): void
    {
        [$company, $branch, $project, $actor] = $this->mainFixture();
        $service = app(SCurveService::class);

        // Proyek Closed tetap terbaca sebagai histori (tanpa
        // pemeriksaan Closed/periode pada jalur baca).
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $result = $service->forProject($project->id, $actor, new DateTimeImmutable('2026-04-30'));
        $this->assertSame('32.0000', $result['deviation']['actual_cumulative_percent']);

        // Aktor company lain di luar withinReadScope proyek ditolak.
        $otherCompany = Company::factory()->create(['code' => 'OTR']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);

        $this->assertAuthorizationDenied(
            fn () => $service->forProject($project->id, $outsider, new DateTimeImmutable('2026-04-30')),
        );
    }

    public function test_missing_exchange_rate_propagates_fail_closed_from_budget_actual(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = $this->approvedRevision($project, $actor);
        $item = $this->rabItem($revision, $project, [
            'code' => 'EUR1', 'currency_code' => 'EUR', 'volume' => '1.0000', 'unit_price' => '100.00',
        ]);
        StockMovement::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_item_id' => $item->id, 'type' => StockMovement::TYPE_OUT, 'currency_code' => 'EUR',
            'quantity' => '1.0000', 'unit_cost' => '100.0000', 'movement_date' => '2026-03-12',
            'created_by' => $actor->id,
        ]);

        // Tanpa ExchangeRate EUR->IDR, EXCHANGE_RATE_NOT_FOUND dari
        // BudgetActualService diteruskan apa adanya (fail-closed).
        try {
            app(SCurveService::class)->forProject($project->id, $actor);
            $this->fail('Harus melempar DomainException EXCHANGE_RATE_NOT_FOUND.');
        } catch (DomainException $e) {
            $this->assertSame('EXCHANGE_RATE_NOT_FOUND', $e->getMessage());
        }
    }

    public function test_curve_specific_queries_are_constant_regardless_of_item_count(): void
    {
        // Ruling Oscar P-1: yang ter-pin adalah query KHUSUS kurva
        // baru (fetch kurva rencana + satu query agregasi entry
        // Approved) yang konstan terhadap jumlah item — bukan
        // angka total absolut (BudgetActualService existing
        // menjalankan >=4 query komponen per item).
        [$projectOne, $actorOne] = $this->scaleFixture(1, 'SCL001', 'SC1');
        [$projectMany, $actorMany] = $this->scaleFixture(5, 'SCL005', 'SC5');

        $one = $this->curveQueryCounts($projectOne, $actorOne);
        $many = $this->curveQueryCounts($projectMany, $actorMany);

        $this->assertSame(1, $one['schedule_curve_points']);
        $this->assertSame(1, $one['progress_entries']);
        $this->assertSame($one, $many);
    }

    public function test_s_curve_page_accessible_with_permission_and_denied_without(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor] = $this->mainFixture();
        $actor->givePermissionTo(['reports.curve.view']);

        // Tanggal acuan halaman adalah hari ini; bekukan sesudah
        // titik April fixture agar assertion deviasi deterministik.
        $this->travelTo(new DateTimeImmutable('2026-05-01 09:00:00'));

        // Aktor berpermission membuka halaman (HTTP 200) dan melihat
        // petunjuk pemilihan proyek sebelum memilih.
        $this->actingAs($actor);
        $this->get('/admin/kurva-s')
            ->assertOk()
            ->assertSee('Pilih proyek');

        // Memilih proyek menampilkan titik kurva dan ringkasan deviasi.
        Livewire::test(SCurvePage::class)
            ->fillForm(['project_id' => $project->id])
            ->assertSee('31/03/2026')
            ->assertSee('Tertinggal 18%')
            ->assertSee('-18%')
            ->assertDontSee('2026-03-31')
            ->assertDontSee('-18.0000');

        // Aktor tanpa permission ditolak akses halaman.
        $denied = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->actingAs($denied);
        $this->get('/admin/kurva-s')->assertForbidden();
    }

    /**
     * Fixture utama: revisi Approved berjalan item A (vol 100,
     * bobot 40.0000) dan B (vol 100, bobot 60.0000); opname
     * Approved Mar/Apr; Draft A dan Approved revisi Superseded
     * sebagai pengecoh; kurva rencana snapshot Feb 10 / Mar 25 /
     * Apr 50 (kumulatif, skala 6).
     *
     * @return array{Company, Branch, Project, User}
     */
    private function mainFixture(): array
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        $oldRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_SUPERSEDED, 'approved_by' => $actor->id,
            'approved_at' => '2026-01-05 09:00:00',
        ]);
        $itemOld = $this->rabItem($oldRevision, $project, [
            'code' => 'OLD1', 'volume' => '100.0000', 'unit_price' => '400000.00', 'weight_percent' => '40.0000',
        ]);

        $revision = $this->approvedRevision($project, $actor);
        $itemA = $this->rabItem($revision, $project, [
            'code' => 'A001', 'name' => 'Item A', 'volume' => '100.0000', 'unit_price' => '400000.00', 'weight_percent' => '40.0000',
        ]);
        $itemB = $this->rabItem($revision, $project, [
            'code' => 'B001', 'name' => 'Item B', 'volume' => '100.0000', 'unit_price' => '600000.00', 'weight_percent' => '60.0000',
        ]);

        $opnameOld = $this->opname($project, 'OPN-OLD1', '2026-02-28', OpnamePeriod::STATUS_APPROVED);
        $opname1 = $this->opname($project, 'OPN-T801', '2026-03-31', OpnamePeriod::STATUS_APPROVED);
        $opname2 = $this->opname($project, 'OPN-T802', '2026-04-30', OpnamePeriod::STATUS_APPROVED);
        $report = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'reported_by' => $actor->id, 'report_date' => '2026-03-15', 'status' => DailyReport::STATUS_DRAFT,
        ]);

        $this->progressEntry($report, $project, $itemA, $opname1, '50.0000', '2026-03-15', ProgressEntry::STATUS_APPROVED);
        $this->progressEntry($report, $project, $itemB, $opname2, '20.0000', '2026-04-15', ProgressEntry::STATUS_APPROVED);
        // Pengecoh: Draft tidak terhitung.
        $this->progressEntry($report, $project, $itemA, $opname1, '50.0000', '2026-03-20', ProgressEntry::STATUS_DRAFT);
        // Pengecoh: Approved revisi Superseded tidak terhitung.
        $this->progressEntry($report, $project, $itemOld, $opnameOld, '100.0000', '2026-02-15', ProgressEntry::STATUS_APPROVED);

        $this->plannedPoint($project, $revision, '2026-02-28', '10.000000', '10.000000');
        $this->plannedPoint($project, $revision, '2026-03-31', '15.000000', '25.000000');
        $this->plannedPoint($project, $revision, '2026-04-30', '25.000000', '50.000000');

        return [$company, $branch, $project, $actor];
    }

    /**
     * Fixture skala query: satu proyek dengan N item (masing-masing
     * satu entry Approved volume 10.0000 pada opname yang sama),
     * satu titik rencana. Bobot per item = 100/N persen.
     *
     * @return array{Project, User}
     */
    private function scaleFixture(int $itemCount, string $projectCode, string $companyCode): array
    {
        $company = Company::factory()->create(['code' => $companyCode]);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => $projectCode,
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        $revision = $this->approvedRevision($project, $actor);
        $opname = $this->opname($project, 'OPN-'.$projectCode, '2026-03-31', OpnamePeriod::STATUS_APPROVED);
        $report = DailyReport::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'reported_by' => $actor->id, 'report_date' => '2026-03-15', 'status' => DailyReport::STATUS_DRAFT,
        ]);
        $weight = bcdiv('100', (string) $itemCount, 4);

        for ($i = 1; $i <= $itemCount; $i++) {
            $item = $this->rabItem($revision, $project, [
                'code' => sprintf('I%03d', $i), 'volume' => '100.0000', 'unit_price' => '100000.00',
                'weight_percent' => $weight,
            ]);
            $this->progressEntry($report, $project, $item, $opname, '10.0000', '2026-03-15', ProgressEntry::STATUS_APPROVED);
        }

        $this->plannedPoint($project, $revision, '2026-03-31', '10.000000', '10.000000');

        return [$project, $actor];
    }

    /**
     * @return array{schedule_curve_points: int, progress_entries: int}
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

        $counts = ['schedule_curve_points' => 0, 'progress_entries' => 0];

        foreach ($log as $entry) {
            foreach (array_keys($counts) as $table) {
                if (str_contains((string) $entry['query'], $table)) {
                    $counts[$table]++;
                }
            }
        }

        return $counts;
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        return [$company, $branch, $project, $actor];
    }

    private function approvedRevision(Project $project, User $actor): RabRevision
    {
        return RabRevision::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_by' => (int) $actor->id,
            'approved_at' => '2026-03-01 09:00:00',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rabItem(RabRevision $revision, Project $project, array $overrides = []): RabItem
    {
        return RabItem::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'currency_code' => 'IDR',
        ], $overrides));
    }

    private function opname(Project $project, string $number, string $periodEnd, string $status): OpnamePeriod
    {
        return OpnamePeriod::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'number' => $number,
            'period_start' => '2026-01-01',
            'period_end' => $periodEnd,
            'status' => $status,
        ]);
    }

    private function progressEntry(
        DailyReport $report,
        Project $project,
        RabItem $item,
        OpnamePeriod $opname,
        string $periodVolume,
        string $progressDate,
        string $status,
    ): ProgressEntry {
        return ProgressEntry::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'daily_report_id' => (int) $report->id,
            'rab_item_id' => (int) $item->id,
            'opname_period_id' => (int) $opname->id,
            'measured_by' => (int) $report->reported_by,
            'progress_date' => $progressDate,
            'period_volume' => $periodVolume,
            'status' => $status,
        ]);
    }

    private function plannedPoint(Project $project, RabRevision $revision, string $curveDate, string $daily, string $cumulative): ScheduleCurvePoint
    {
        return ScheduleCurvePoint::create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'curve_date' => $curveDate,
            'daily_weight_percent' => $daily,
            'cumulative_weight_percent' => $cumulative,
        ]);
    }

    private function assertAuthorizationDenied(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }
}

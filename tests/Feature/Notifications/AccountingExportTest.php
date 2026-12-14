<?php

namespace Tests\Feature\Notifications;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\User;
use App\Domains\Master\Support\PermissionCatalog;
use App\Domains\Notifications\Services\AccountingExportService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ekspor jurnal CSV akuntansi (Task 6 Tahap 8): proyeksi baca
 * murni atas FinancialTransaction dengan mapping akun dari
 * config/accounting.php. Kategori dalam hasil tanpa mapping
 * (atau entri tanpa debit/credit terisi) gagal fail-closed
 * sebelum CSV dibangun — tidak ada CSV parsial dan tidak ada
 * mapping diam-diam ke akun default karangan.
 */
class AccountingExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_journal_csv_matches_cash_rows_and_account_mapping(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        // Kas fixture: termin_receipt 19000000.00 (2026-05-10, proyek PRJ001) dan
        // payable_payment 5000000.00 (2026-05-11).
        $this->cashRow($company, $branch, $project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_IN,
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'transaction_date' => '2026-05-10',
            'amount' => '19000000.00',
            'amount_project_currency' => '19000000.00',
            'reference' => 'TRM-001',
            'counterparty_name' => 'PT Pemberi Kerja',
            // Koma + kutip membuktikan fputcsv/str_getcsv round-trip.
            'notes' => 'Penerimaan termin 1, "tahap I"',
        ]);
        $this->cashRow($company, $branch, $project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_PAYABLE_PAYMENT,
            'transaction_date' => '2026-05-11',
            'amount' => '5000000.00',
            'amount_project_currency' => '5000000.00',
            'reference' => 'BKT-PAY-001',
            'counterparty_name' => 'PT Sumber Material',
            'notes' => 'Pelunasan hutang material',
        ]);
        // Baris lintas mata uang: jurnal memakai amount_project_currency
        // snapshot transaksi apa adanya (tidak mengonversi ulang), dan
        // mata_uang_proyek adalah mata uang proyek, bukan mata uang transaksi.
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_by' => $actor->id, 'approved_at' => '2026-03-01 09:00:00',
        ]);
        $rabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'rab_revision_id' => $revision->id, 'code' => 'A001', 'currency_code' => 'IDR',
        ]);
        $this->cashRow($company, $branch, $project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-05-12',
            'amount' => '250.00',
            'currency_code' => 'USD',
            'exchange_rate_to_project' => '16000.000000',
            'amount_project_currency' => '4000000.00',
            'reference' => 'BKT-USD-001',
            'rab_item_id' => $rabItem->id,
        ]);

        $service = app(AccountingExportService::class);
        $csv = $service->journalCsv($project->id, '2026-05-01', '2026-05-31', $actor);

        // Pecah journalCsv dengan str_getcsv per baris.
        $lines = array_map('str_getcsv', explode("\n", trim($csv)));

        $this->assertSame(
            ['tanggal', 'kode_proyek', 'kategori', 'akun_debit', 'akun_kredit', 'debit_amount', 'credit_amount', 'mata_uang_proyek', 'referensi', 'lawan_transaksi', 'kode_rab_item', 'keterangan'],
            $lines[0],
        );
        $this->assertSame(['1101', '4101'], [$lines[1][3], $lines[1][4]]); // termin_receipt debit kas, kredit pendapatan
        $this->assertSame('19000000.00', $lines[1][5]);
        $this->assertSame('19000000.00', $lines[1][6]);
        $this->assertSame(['2101', '1101'], [$lines[2][3], $lines[2][4]]);

        $this->assertSame('2026-05-10', $lines[1][0]);
        $this->assertSame('PRJ001', $lines[1][1]);
        $this->assertSame('termin_receipt', $lines[1][2]);
        $this->assertSame('IDR', $lines[1][7]);
        $this->assertSame('TRM-001', $lines[1][8]);
        $this->assertSame('PT Pemberi Kerja', $lines[1][9]);
        $this->assertSame('', $lines[1][10]);
        $this->assertSame('Penerimaan termin 1, "tahap I"', $lines[1][11]);

        // Urutan deterministik (tanggal, lalu id) dan nominal snapshot proyek.
        $this->assertSame(['5101', '1101'], [$lines[3][3], $lines[3][4]]);
        $this->assertSame('4000000.00', $lines[3][5]);
        $this->assertSame('4000000.00', $lines[3][6]);
        $this->assertSame('IDR', $lines[3][7]);
        $this->assertSame('A001', $lines[3][10]);

        // journalRows adalah sumber yang sama dengan journalCsv.
        $rows = $service->journalRows($project->id, '2026-05-01', '2026-05-31', $actor);
        $this->assertSame($lines[0], array_keys($rows[0]));
        $this->assertSame('termin_receipt', $rows[0]['kategori']);
        $this->assertSame($rows[0]['debit_amount'], $rows[0]['credit_amount']);
        $this->assertSame('19000000.00', $rows[0]['debit_amount']);
        $this->assertSame('4000000.00', $rows[2]['debit_amount']);

        // Proyeksi baca: ekspor ulang identik dan ledger tidak berubah.
        $countBefore = FinancialTransaction::query()->count();
        $csvAgain = $service->journalCsv($project->id, '2026-05-01', '2026-05-31', $actor);
        $this->assertSame($csv, $csvAgain);
        $this->assertSame($countBefore, FinancialTransaction::query()->count());
    }

    public function test_missing_account_mapping_fails_closed_without_partial_csv(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $this->cashRow($company, $branch, $project, $actor, [
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-05-12',
            'amount' => '1000000.00',
            'amount_project_currency' => '1000000.00',
        ]);
        $this->cashRow($company, $branch, $project, $actor, [
            'direction' => FinancialTransaction::DIRECTION_IN,
            'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'transaction_date' => '2026-05-10',
            'amount' => '19000000.00',
            'amount_project_currency' => '19000000.00',
        ]);

        $service = app(AccountingExportService::class);

        // Config runtime menghapus kategori direct_cost yang ada di rentang:
        // gagal sebelum CSV dibangun (tidak ada CSV parsial yang dikembalikan).
        $map = config('accounting.journal_account_map');
        $this->assertIsArray($map);
        unset($map[FinancialTransaction::CATEGORY_DIRECT_COST]);
        config(['accounting.journal_account_map' => $map]);

        try {
            $service->journalCsv($project->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar ACCOUNTING_ACCOUNT_MAPPING_MISSING.');
        } catch (DomainException $e) {
            $this->assertSame('ACCOUNTING_ACCOUNT_MAPPING_MISSING', $e->getMessage());
        }

        try {
            $service->journalRows($project->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar ACCOUNTING_ACCOUNT_MAPPING_MISSING.');
        } catch (DomainException $e) {
            $this->assertSame('ACCOUNTING_ACCOUNT_MAPPING_MISSING', $e->getMessage());
        }

        // Entri tanpa credit terisi juga fail-closed.
        $map[FinancialTransaction::CATEGORY_DIRECT_COST] = ['debit' => '5101'];
        config(['accounting.journal_account_map' => $map]);

        try {
            $service->journalCsv($project->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar ACCOUNTING_ACCOUNT_MAPPING_MISSING.');
        } catch (DomainException $e) {
            $this->assertSame('ACCOUNTING_ACCOUNT_MAPPING_MISSING', $e->getMessage());
        }

        // Kategori tanpa mapping di luar rentang hasil tidak memblokir:
        // pemeriksaan hanya atas kategori yang benar-benar ada dalam rentang.
        $csv = $service->journalCsv($project->id, '2026-05-01', '2026-05-11', $actor);
        $lines = array_map('str_getcsv', explode("\n", trim($csv)));
        $this->assertCount(2, $lines);
        $this->assertSame('termin_receipt', $lines[1][2]);
    }

    public function test_journal_respects_date_range_and_actor_scope(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        $this->cashRow($company, $branch, $project, $actor, [
            'transaction_date' => '2026-05-10',
            'reference' => 'BKT-IN',
        ]);
        $this->cashRow($company, $branch, $project, $actor, [
            'transaction_date' => '2026-04-30',
            'reference' => 'BKT-BEFORE',
        ]);
        $this->cashRow($company, $branch, $project, $actor, [
            'transaction_date' => '2026-06-01',
            'reference' => 'BKT-AFTER',
        ]);

        $otherCompany = Company::factory()->create(['code' => 'OTR']);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id, 'code' => 'SBY']);
        $otherProject = Project::factory()->create([
            'company_id' => $otherCompany->id, 'branch_id' => $otherBranch->id, 'code' => 'PRJ999',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $this->cashRow($otherCompany, $otherBranch, $otherProject, $actor, [
            'transaction_date' => '2026-05-10',
            'reference' => 'BKT-LAIN',
        ]);

        // Scope lenient cabang: proyek level company (branch null)
        // se-company terbaca aktor terikat cabang; proyek cabang
        // lain se-company tidak.
        $companyLevelProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'code' => 'PRJ002',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $this->cashRow($company, $branch, $companyLevelProject, $actor, [
            'branch_id' => null,
            'transaction_date' => '2026-05-10',
            'reference' => 'BKT-COMPANY-LEVEL',
        ]);
        $bdgBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'BDG']);
        $otherBranchProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $bdgBranch->id, 'code' => 'PRJ003',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $this->cashRow($company, $bdgBranch, $otherBranchProject, $actor, [
            'transaction_date' => '2026-05-10',
            'reference' => 'BKT-CABANG-LAIN',
        ]);

        $service = app(AccountingExportService::class);

        // Rentang + scope: hanya baris dalam rentang proyek terbaca aktor.
        $rows = $service->journalRows(null, '2026-05-01', '2026-05-31', $actor);
        $this->assertSame(['BKT-IN', 'BKT-COMPANY-LEVEL'], array_column($rows, 'referensi'));

        $rows = $service->journalRows($project->id, '2026-05-01', '2026-05-31', $actor);
        $this->assertSame(['BKT-IN'], array_column($rows, 'referensi'));

        // Proyek eksplisit lintas scope -> AuthorizationException.
        try {
            $service->journalRows($otherProject->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            $service->journalCsv($otherProject->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // Proyek cabang lain se-company juga di luar scope baca lenient.
        try {
            $service->journalRows($otherBranchProject->id, '2026-05-01', '2026-05-31', $actor);
            $this->fail('Harus melempar AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_journal_rejects_inverted_range(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        try {
            app(AccountingExportService::class)->journalRows($project->id, '2026-05-31', '2026-05-01', $actor);
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_to', $e->errors());
        }
    }

    public function test_journal_rejects_malformed_dates(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(AccountingExportService::class);

        try {
            $service->journalRows($project->id, '2026/05/01', '2026-05-31', $actor);
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_from', $e->errors());
        }

        try {
            $service->journalRows($project->id, '2026-05-01', '2026-02-30', $actor);
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_to', $e->errors());
        }

        try {
            $service->journalRows($project->id, '', '2026-05-31', $actor);
            $this->fail('Harus melempar ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date_from', $e->errors());
        }
    }

    public function test_accounting_config_defaults_cover_all_eight_categories(): void
    {
        $this->assertSame([
            'termin_receipt' => ['debit' => '1101', 'credit' => '4101'],
            'payable_payment' => ['debit' => '2101', 'credit' => '1101'],
            'payroll_payment' => ['debit' => '6101', 'credit' => '1101'],
            'retention_release' => ['debit' => '2102', 'credit' => '1101'],
            'direct_cost' => ['debit' => '5101', 'credit' => '1101'],
            'overhead' => ['debit' => '5201', 'credit' => '1101'],
            'other_income' => ['debit' => '1101', 'credit' => '4901'],
            'other_expense' => ['debit' => '5901', 'credit' => '1101'],
        ], config('accounting.journal_account_map'));

        $this->assertContains('notifications.accounting-exports.create', PermissionCatalog::all());
    }

    public function test_journal_csv_header_only_when_range_empty(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        $csv = app(AccountingExportService::class)
            ->journalCsv($project->id, '2026-01-01', '2026-01-31', $actor);

        $lines = array_map('str_getcsv', explode("\n", trim($csv)));
        $this->assertSame(
            ['tanggal', 'kode_proyek', 'kategori', 'akun_debit', 'akun_kredit', 'debit_amount', 'credit_amount', 'mata_uang_proyek', 'referensi', 'lawan_transaksi', 'kode_rab_item', 'keterangan'],
            $lines[0],
        );
        $this->assertCount(1, $lines);
    }

    /**
     * @return array{Company, Branch, Project, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'EXK']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        return [$company, $branch, $project, $actor];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function cashRow(Company $company, Branch $branch, Project $project, User $actor, array $overrides = []): FinancialTransaction
    {
        return FinancialTransaction::factory()->create(array_merge([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'transaction_date' => '2026-05-10',
            'amount' => '1000000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '1000000.00',
            'recorded_by' => $actor->id,
        ], $overrides));
    }
}

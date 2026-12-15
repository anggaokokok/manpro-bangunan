<?php

namespace Tests\Feature\Finance;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Finance\Filament\Pages\BudgetActualPage;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Services\BudgetActualService;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Currency\Models\ExchangeRate;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\StockMovement;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetActualTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_actual_per_item_sums_material_subcon_payroll_and_direct_cash(): void
    {
        // Revisi Approved berjalan: RabItem A volume 100.0000 x unit_price 200000.00 -> budget 20000000.00 IDR.
        // Komponen item A (semua IDR):
        // - StockMovement out qty 10.0000 unit_cost 150000.0000 rab A -> material 1500000.00
        // - Payable subkon rab A qty 5.0000 x 300000.00 -> subcontractor 1500000.00
        // - PayrollEntry rab A amount 800000.00 -> payroll 800000.00
        // - FinancialTransaction manual direct_cost rab A (via createManual) 200000.00 -> direct 200000.00
        [$company, $branch, $project, $actor, $revision, $itemA, $subPayable] = $this->mainFixture();

        // Service baca read-only murni: tidak ada baris baru pada
        // ledger komponen mana pun, dan tidak ada audit baru.
        $countsBefore = [
            FinancialTransaction::query()->count(),
            StockMovement::query()->count(),
            Payable::query()->count(),
            PayrollEntry::query()->count(),
            AuditLog::query()->count(),
        ];

        $row = app(BudgetActualService::class)->forRabItem($itemA, $actor);

        $this->assertSame([
            FinancialTransaction::query()->count(),
            StockMovement::query()->count(),
            Payable::query()->count(),
            PayrollEntry::query()->count(),
            AuditLog::query()->count(),
        ], $countsBefore);

        $this->assertSame((int) $itemA->id, $row['rab_item_id']);
        $this->assertSame('A001', $row['rab_code']);
        $this->assertSame('Item A', $row['rab_name']);
        $this->assertSame('20000000.00', $row['budget_amount']);
        $this->assertSame('1500000.00', $row['material_actual_amount']);
        $this->assertSame('1500000.00', $row['subcontractor_actual_amount']);
        $this->assertSame('800000.00', $row['payroll_actual_amount']);
        $this->assertSame('200000.00', $row['direct_cash_amount']);
        $this->assertSame('4000000.00', $row['actual_amount']);
        $this->assertSame('16000000.00', $row['variance_amount']);
    }

    public function test_budget_actual_excludes_settlement_cash_and_supplier_payable(): void
    {
        // Review Focus 5: bayar penuh payable subkon di atas lewat payPayable (cash keluar nyata
        // tercatat) -> baris actual TIDAK berubah (tetap 4000000.00 pada fixture yang sama).
        // Payable supplier rab A computedAmount 2000000.00 (factory/roll receipt) -> tidak menambah actual.
        [$company, $branch, $project, $actor, $revision, $itemA, $subPayable] = $this->mainFixture();
        $service = app(BudgetActualService::class);

        // Payable supplier rab A 10.0000 x 200000.00 = 2000000.00: sudah
        // terwakili valuasi material terpakai, tidak dihitung ulang.
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $supplierPayable = Payable::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'supplier_id' => $supplier->id, 'subcontractor_id' => null, 'rab_item_id' => $itemA->id,
            'quantity' => '10.0000', 'unit_price' => '200000.00', 'currency_code' => 'IDR',
            'payable_date' => '2026-03-11', 'status' => Payable::STATUS_OPEN,
        ]);
        $this->assertSame('2000000.00', $supplierPayable->computedAmount());

        // Movement in dan adjustment ber-rab_item tidak masuk komponen
        // material (hanya type out yang dihitung).
        $this->stockMovement($project, $itemA, $actor, [
            'type' => StockMovement::TYPE_IN, 'quantity' => '10.0000', 'unit_cost' => '150000.0000',
        ]);
        $this->stockMovement($project, $itemA, $actor, [
            'type' => StockMovement::TYPE_ADJUSTMENT, 'quantity' => '-1.0000', 'unit_cost' => '150000.0000',
        ]);

        $rowBefore = $service->forRabItem($itemA, $actor);
        $this->assertSame('4000000.00', $rowBefore['actual_amount']);
        $this->assertSame('1500000.00', $rowBefore['material_actual_amount']);
        $this->assertSame('1500000.00', $rowBefore['subcontractor_actual_amount']);
        $this->assertSame('200000.00', $rowBefore['direct_cash_amount']);

        // Bayar penuh payable subkon: kas payable_payment nyata
        // tercatat dengan jejak rab_item_id item A, tetapi tidak
        // pernah masuk komponen actual mana pun.
        app(FinancialTransactionService::class)->payPayable([
            'payable_id' => $subPayable->id, 'transaction_date' => '2026-03-20', 'amount' => '1500000.00',
        ], $actor);

        $payment = FinancialTransaction::query()
            ->where('category', FinancialTransaction::CATEGORY_PAYABLE_PAYMENT)
            ->sole();
        $this->assertSame((int) $itemA->id, (int) $payment->rab_item_id);
        $this->assertSame((int) $subPayable->id, (int) $payment->payable_id);

        $rowAfter = $service->forRabItem($itemA, $actor);
        $this->assertSame('4000000.00', $rowAfter['actual_amount']);
        $this->assertSame('16000000.00', $rowAfter['variance_amount']);
        $this->assertSame($rowBefore, $rowAfter);
    }

    public function test_for_project_lists_only_current_approved_revision_items_and_overhead(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        // Revisi lama Superseded beserta komponennya tidak muncul.
        $oldRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_SUPERSEDED, 'approved_by' => $actor->id,
            'approved_at' => '2026-01-05 09:00:00',
        ]);
        $itemOld = $this->rabItem($oldRevision, $project, $actor, [
            'code' => 'OLD1', 'volume' => '10.0000', 'unit_price' => '100000.00',
        ]);
        $this->stockMovement($project, $itemOld, $actor, [
            'quantity' => '5.0000', 'unit_cost' => '100000.0000',
        ]);

        // Revisi Approved berjalan dengan dua item (terurut RabItem.id).
        $revision = $this->approvedRevision($project, $actor);
        $itemNew = $this->rabItem($revision, $project, $actor, [
            'code' => 'NEW1', 'name' => 'Item Baru', 'volume' => '10.0000', 'unit_price' => '100000.00',
        ]);
        $itemNew2 = $this->rabItem($revision, $project, $actor, [
            'code' => 'NEW2', 'name' => 'Item Baru 2', 'volume' => '1.0000', 'unit_price' => '50000.00',
        ]);
        $this->stockMovement($project, $itemNew, $actor, [
            'quantity' => '1.0000', 'unit_cost' => '200000.0000',
        ]);

        $service = app(BudgetActualService::class);
        $rowBefore = $service->forRabItem($itemNew, $actor);
        $this->assertSame('200000.00', $rowBefore['actual_amount']);

        // Overhead proyek level proyek: tidak mengubah baris item.
        $this->overheadCash($project, $actor, '300000.00', '2026-03-16');
        $this->overheadCash($project, $actor, '150000.00', '2026-03-17');
        $this->assertSame('450000.00', $service->overheadForProject((int) $project->id, $actor));
        $this->assertSame($rowBefore, $service->forRabItem($itemNew, $actor));

        $result = $service->forProject((int) $project->id, $actor);

        $this->assertSame((int) $project->id, $result['project_id']);
        $this->assertSame('IDR', $result['currency_code']);
        $this->assertSame((int) $revision->id, $result['rab_revision_id']);
        $this->assertSame('450000.00', $result['overhead_amount']);
        $this->assertSame(
            [(int) $itemNew->id, (int) $itemNew2->id],
            array_map(static fn (array $row): int => (int) $row['rab_item_id'], $result['items']),
        );
        $this->assertSame('1000000.00', $result['items'][0]['budget_amount']);
        $this->assertSame('200000.00', $result['items'][0]['material_actual_amount']);

        // Totals = bcadd per kolom seluruh item revisi berjalan.
        $this->assertSame('1050000.00', $result['totals']['budget_amount']);
        $this->assertSame('200000.00', $result['totals']['material_actual_amount']);
        $this->assertSame('0.00', $result['totals']['subcontractor_actual_amount']);
        $this->assertSame('0.00', $result['totals']['payroll_actual_amount']);
        $this->assertSame('0.00', $result['totals']['direct_cash_amount']);
        $this->assertSame('200000.00', $result['totals']['actual_amount']);
        $this->assertSame('850000.00', $result['totals']['variance_amount']);
    }

    public function test_cross_currency_component_converts_at_component_date(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        // Rate USD->IDR ter-seed effective 2026-03-01 untuk company ini.
        ExchangeRate::factory()->create([
            'company_id' => $company->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_at' => '2026-03-01 00:00:00',
        ]);

        $revision = $this->approvedRevision($project, $actor, ['approved_at' => '2026-03-05 10:00:00']);
        // Budget USD 2.0000 x 100.00 = 200.00 USD, dikonversi pada
        // approved_at revisi -> 3200000.00 IDR.
        $item = $this->rabItem($revision, $project, $actor, [
            'code' => 'USD1', 'currency_code' => 'USD', 'volume' => '2.0000', 'unit_price' => '100.00',
        ]);
        // Material USD: computedTotal 1000.00 USD pada movement_date
        // 2026-03-12 -> 16000000.00 IDR.
        $this->stockMovement($project, $item, $actor, [
            'quantity' => '10.0000', 'unit_cost' => '100.0000', 'currency_code' => 'USD',
            'movement_date' => '2026-03-12',
        ]);
        // Subkon USD 1.0000 x 25.00 pada payable_date 2026-03-10 -> 400000.00 IDR.
        $this->subcontractorPayable($project, $item, $actor, '1.0000', '25.00', '2026-03-10', 'USD');
        // Payroll USD 50.00 pada period_end 2026-03-31 -> 800000.00 IDR.
        $this->payrollEntry($project, $item, $actor, '50.00', 'USD', '2026-03-31');

        $row = app(BudgetActualService::class)->forRabItem($item, $actor);

        $this->assertSame('3200000.00', $row['budget_amount']);
        $this->assertSame('16000000.00', $row['material_actual_amount']);
        $this->assertSame('400000.00', $row['subcontractor_actual_amount']);
        $this->assertSame('800000.00', $row['payroll_actual_amount']);
        $this->assertSame('0.00', $row['direct_cash_amount']);
        $this->assertSame('17200000.00', $row['actual_amount']);
        $this->assertSame('-14000000.00', $row['variance_amount']);
    }

    public function test_cross_currency_component_without_rate_fails_closed(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = $this->approvedRevision($project, $actor);
        $item = $this->rabItem($revision, $project, $actor, [
            'code' => 'EUR1', 'currency_code' => 'EUR', 'volume' => '1.0000', 'unit_price' => '100.00',
        ]);
        $this->stockMovement($project, $item, $actor, [
            'quantity' => '1.0000', 'unit_cost' => '100.0000', 'currency_code' => 'EUR',
            'movement_date' => '2026-03-12',
        ]);

        // Tanpa baris ExchangeRate EUR->IDR, snapshotRate null ->
        // EXCHANGE_RATE_NOT_FOUND fail-closed (bukan toleransi/skip).
        $this->assertDomainCode(
            fn () => app(BudgetActualService::class)->forRabItem($item, $actor),
            'EXCHANGE_RATE_NOT_FOUND',
        );
    }

    public function test_budget_actual_readable_on_closed_project_and_rejects_out_of_scope_actor(): void
    {
        [$company, $branch, $project, $actor, $revision, $itemA, $subPayable] = $this->mainFixture();
        $this->overheadCash($project, $actor, '100000.00', '2026-03-16');
        $service = app(BudgetActualService::class);

        // Proyek Closed tetap terbaca sebagai histori (tanpa
        // pemeriksaan Closed/periode pada jalur baca).
        $project->forceFill(['status' => Project::STATUS_CLOSED])->saveQuietly();

        $row = $service->forRabItem($itemA, $actor);
        $this->assertSame('4000000.00', $row['actual_amount']);

        $result = $service->forProject((int) $project->id, $actor);
        $this->assertSame('4000000.00', $result['totals']['actual_amount']);
        $this->assertSame('100000.00', $result['overhead_amount']);
        $this->assertSame('100000.00', $service->overheadForProject((int) $project->id, $actor));

        // Aktor company lain di luar withinReadScope proyek ditolak.
        $otherCompany = Company::factory()->create(['code' => 'OTR']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'branch_id' => null]);

        $this->assertAuthorizationDenied(fn () => $service->forRabItem($itemA, $outsider));
        $this->assertAuthorizationDenied(fn () => $service->forProject((int) $project->id, $outsider));
        $this->assertAuthorizationDenied(fn () => $service->overheadForProject((int) $project->id, $outsider));
    }

    public function test_for_project_without_approved_revision_returns_empty_items(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();

        // Hanya revisi Draft (belum ada Approved berjalan).
        RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $this->overheadCash($project, $actor, '100000.00', '2026-03-16');

        $result = app(BudgetActualService::class)->forProject((int) $project->id, $actor);

        $this->assertSame((int) $project->id, $result['project_id']);
        $this->assertSame('IDR', $result['currency_code']);
        $this->assertNull($result['rab_revision_id']);
        $this->assertSame([], $result['items']);
        $this->assertSame([
            'budget_amount' => '0.00',
            'material_actual_amount' => '0.00',
            'subcontractor_actual_amount' => '0.00',
            'payroll_actual_amount' => '0.00',
            'direct_cash_amount' => '0.00',
            'actual_amount' => '0.00',
            'variance_amount' => '0.00',
        ], $result['totals']);
        // Overhead tetap dihitung saat revisi Approved kosong (P9).
        $this->assertSame('100000.00', $result['overhead_amount']);
    }

    public function test_for_project_not_found_or_archived_throws_model_not_found(): void
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $service = app(BudgetActualService::class);

        try {
            $service->forProject(999999, $actor);
            $this->fail('Harus melempar ModelNotFoundException untuk proyek tak dikenal.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }

        $archived = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $archived->delete();

        try {
            $service->forProject((int) $archived->id, $actor);
            $this->fail('Harus melempar ModelNotFoundException untuk proyek terarsip.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }
    }

    public function test_budget_actual_page_accessible_with_permission_and_denied_without(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $actor, $revision, $itemA, $subPayable] = $this->mainFixture();
        $actor->givePermissionTo(['finance.budget-actual.view']);

        // Aktor berpermission membuka halaman (HTTP 200) dan melihat
        // petunjuk pemilihan proyek sebelum memilih.
        $this->actingAs($actor);
        $this->get('/admin/budget-actual')
            ->assertOk()
            ->assertSee('Pilih proyek');

        // Memilih proyek menampilkan tabel budget vs actual item.
        Livewire::test(BudgetActualPage::class)
            ->fillForm(['project_id' => $project->id])
            ->assertSee('Rp20.000.000')
            ->assertSee('Hemat Rp16.000.000')
            ->assertSee('20%')
            ->assertDontSee('20000000.00')
            ->assertDontSee('16000000.00');

        // Proyek dengan komponen EUR tanpa kurs: halaman
        // menampilkan pesan EXCHANGE_RATE_NOT_FOUND, bukan 500
        // dan bukan angka parsial.
        $eurProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002',
            'currency_code' => 'IDR', 'status' => Project::STATUS_ACTIVE,
        ]);
        $eurRevision = $this->approvedRevision($eurProject, $actor);
        $eurItem = $this->rabItem($eurRevision, $eurProject, $actor, [
            'code' => 'EUR1', 'currency_code' => 'EUR', 'volume' => '1.0000', 'unit_price' => '100.00',
        ]);
        $this->stockMovement($eurProject, $eurItem, $actor, [
            'quantity' => '1.0000', 'unit_cost' => '100.0000', 'currency_code' => 'EUR',
        ]);

        Livewire::test(BudgetActualPage::class)
            ->fillForm(['project_id' => $eurProject->id])
            ->assertSee('EXCHANGE_RATE_NOT_FOUND');

        // Aktor tanpa permission ditolak akses halaman.
        $denied = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->actingAs($denied);
        $this->get('/admin/budget-actual')->assertForbidden();
    }

    /**
     * Fixture utama brief: proyek IDR Active, revisi Approved
     * approved_at 2026-03-01, item A 100.0000 x 200000.00 dengan
     * empat komponen (material out, payable subkon, payroll,
     * kas manual direct_cost).
     *
     * @return array{Company, Branch, Project, User, RabRevision, RabItem, Payable}
     */
    private function mainFixture(): array
    {
        [$company, $branch, $project, $actor] = $this->scenario();
        $revision = $this->approvedRevision($project, $actor);
        $itemA = $this->rabItem($revision, $project, $actor, [
            'code' => 'A001', 'name' => 'Item A', 'volume' => '100.0000', 'unit_price' => '200000.00',
        ]);
        $this->stockMovement($project, $itemA, $actor, [
            'quantity' => '10.0000', 'unit_cost' => '150000.0000', 'movement_date' => '2026-03-12',
        ]);
        $subPayable = $this->subcontractorPayable($project, $itemA, $actor, '5.0000', '300000.00', '2026-03-10', 'IDR');
        $this->payrollEntry($project, $itemA, $actor, '800000.00', 'IDR', '2026-03-31');
        $this->directCash($project, $itemA, $actor, '200000.00', '2026-03-15');

        return [$company, $branch, $project, $actor, $revision, $itemA, $subPayable];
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
        ProjectPeriod::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'year' => 2026, 'month' => 3,
            'status' => ProjectPeriod::STATUS_OPEN,
        ]);

        return [$company, $branch, $project, $actor];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function approvedRevision(Project $project, User $actor, array $overrides = []): RabRevision
    {
        return RabRevision::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'status' => RabRevision::STATUS_APPROVED,
            'approved_by' => (int) $actor->id,
            'approved_at' => '2026-03-01 09:00:00',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rabItem(RabRevision $revision, Project $project, User $actor, array $overrides = []): RabItem
    {
        return RabItem::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_revision_id' => (int) $revision->id,
            'currency_code' => 'IDR',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stockMovement(Project $project, RabItem $item, User $actor, array $overrides = []): StockMovement
    {
        return StockMovement::factory()->create(array_merge([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_item_id' => (int) $item->id,
            'type' => StockMovement::TYPE_OUT,
            'currency_code' => 'IDR',
            'movement_date' => '2026-03-12',
            'created_by' => (int) $actor->id,
        ], $overrides));
    }

    private function subcontractorPayable(
        Project $project,
        RabItem $item,
        User $actor,
        string $quantity,
        string $unitPrice,
        string $payableDate,
        string $currencyCode,
    ): Payable {
        $subcontractor = Subcontractor::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
        ]);
        $po = PurchaseOrder::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'type' => PurchaseOrder::TYPE_SUBCONTRACTOR,
            'supplier_id' => null, 'subcontractor_id' => $subcontractor->id,
            'currency_code' => $currencyCode, 'status' => PurchaseOrder::STATUS_ISSUED,
            'issued_by' => (int) $actor->id,
        ]);
        $poLine = PurchaseOrderLine::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'purchase_order_id' => (int) $po->id, 'rab_item_id' => (int) $item->id,
            'quantity' => $quantity, 'unit_price' => $unitPrice,
        ]);

        return Payable::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'purchase_order_id' => (int) $po->id, 'purchase_order_line_id' => (int) $poLine->id,
            'supplier_id' => null, 'subcontractor_id' => (int) $subcontractor->id,
            'rab_item_id' => (int) $item->id,
            'quantity' => $quantity, 'unit_price' => $unitPrice,
            'currency_code' => $currencyCode, 'payable_date' => $payableDate,
            'status' => Payable::STATUS_OPEN,
        ]);
    }

    private function payrollEntry(
        Project $project,
        RabItem $item,
        User $actor,
        string $amount,
        string $currencyCode,
        string $periodEnd,
    ): PayrollEntry {
        return PayrollEntry::factory()->create([
            'company_id' => (int) $project->company_id,
            'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
            'project_id' => (int) $project->id,
            'rab_item_id' => (int) $item->id,
            'period_start' => '2026-03-01', 'period_end' => $periodEnd,
            'amount' => $amount, 'currency_code' => $currencyCode,
            'recorded_by' => (int) $actor->id,
        ]);
    }

    private function directCash(Project $project, RabItem $item, User $actor, string $amount, string $date): FinancialTransaction
    {
        return app(FinancialTransactionService::class)->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => $date,
            'category' => FinancialTransaction::CATEGORY_DIRECT_COST,
            'amount' => $amount,
            'rab_item_id' => (int) $item->id,
        ], $actor);
    }

    private function overheadCash(Project $project, User $actor, string $amount, string $date): FinancialTransaction
    {
        return app(FinancialTransactionService::class)->createManual([
            'project_id' => (int) $project->id,
            'transaction_date' => $date,
            'category' => FinancialTransaction::CATEGORY_OVERHEAD,
            'amount' => $amount,
        ], $actor);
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

<?php

namespace Database\Seeders;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractAmendment;
use App\Domains\Contract\Models\ContractGuarantee;
use App\Domains\Contract\Models\Project;
use App\Domains\Contract\Models\ProjectHandover;
use App\Domains\Contract\Models\Tender;
use App\Domains\Contract\Models\TenderBid;
use App\Domains\Contract\Models\TenderClarification;
use App\Domains\Contract\Models\TenderParticipant;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Models\DocumentTransmittal;
use App\Domains\Documents\Models\DocumentTransmittalLine;
use App\Domains\Documents\Models\ProjectCorrespondence;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Engineering\Models\ScheduleCurvePoint;
use App\Domains\Engineering\Models\ScheduleMilestone;
use App\Domains\Engineering\Models\ScheduleTask;
use App\Domains\Engineering\Models\ScheduleTaskDependency;
use App\Domains\Field\Models\DailyReport;
use App\Domains\Field\Models\EquipmentEntry;
use App\Domains\Field\Models\FieldSyncConflict;
use App\Domains\Field\Models\ManpowerEntry;
use App\Domains\Field\Models\OpnamePeriod;
use App\Domains\Field\Models\ProgressEntry;
use App\Domains\FieldHR\Models\Attendance;
use App\Domains\FieldHR\Models\PayrollEntry;
use App\Domains\Finance\Models\FinancialTransaction;
use App\Domains\Finance\Models\Invoice;
use App\Domains\Finance\Services\FinancialTransactionService;
use App\Domains\Finance\Services\InvoiceService;
use App\Domains\HSE\Models\Incident;
use App\Domains\HSE\Models\SafetyInspection;
use App\Domains\HSE\Models\ToolboxMeeting;
use App\Domains\Master\Models\AhspLine;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Client;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Equipment;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\MaterialCategory;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Master\Models\Worker;
use App\Domains\Master\Models\WorkItem;
use App\Domains\Master\Models\WorkItemCategory;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Platform\Approvals\Models\ApprovalDelegation;
use App\Domains\Platform\Approvals\Models\ApprovalRequest;
use App\Domains\Platform\Approvals\Services\ApprovalConfigService;
use App\Domains\Platform\Approvals\Services\ApprovalService;
use App\Domains\Platform\Periods\Models\ProjectPeriod;
use App\Domains\Platform\Support\BranchScope;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Procurement\Models\GoodsReceipt;
use App\Domains\Procurement\Models\GoodsReceiptLine;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\Payable;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Models\StockMovement;
use App\Domains\Procurement\Models\StockOpname;
use App\Domains\Procurement\Models\StockOpnameLine;
use App\Domains\Quality\Models\LabTest;
use App\Domains\Quality\Models\NonConformance;
use App\Domains\Quality\Models\QualityInspection;
use App\Domains\Quality\Models\QualityPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Data dummy demo ManPro: satu company DEMO, cab JKT, sembilan user
 * demo, dan empat proyek (tiga Active berjalan + satu Closed).
 *
 * Dipanggil eksplisit lewat `db:seed --class=DemoDataSeeder`
 * (DatabaseSeeder tidak berubah). Dilarang di production.
 *
 * Seluruh tanggal relatif terhadap Carbon::now() — pola rantai
 * meniru TahapDelapanEndToEndTest::scenario()/makeApprovedOpname()
 * dan flow invoice via InvoiceService/ApprovalService/
 * FinancialTransactionService, bukan tanggal absolut test.
 *
 * Idempoten: lookup memakai natural-key deterministik (code/number
 * DEMO-*) dengan withTrashed+restore untuk model SoftDeletes dan
 * tanpa BranchScope; kurva-S dihapus per revisi lewat query set
 * lalu ditulis ulang; invoice service di-guard per
 * opname_period_id; kas factory di-guard lewat reference DEMO-*.
 * Menjalankan seeder dua kali menghasilkan jumlah baris tabel
 * kunci yang sama.
 */
class DemoDataSeeder extends Seeder
{
    /**
     * Jalankan seeder demo.
     *
     * @throws RuntimeException Bila environment production.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoDataSeeder tidak boleh dijalankan di environment production.');
        }

        $this->call([RolesPermissionsSeeder::class, CurrencySeeder::class]);

        ['company' => $company, 'branch' => $branch, 'users' => $users] = $this->seedFoundation();

        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);
        $context->runWith((int) $company->id, (int) $branch->id, (int) $users['pm']->id, function () use ($company, $branch, $users): void {
            DB::transaction(function () use ($company, $branch, $users): void {
                $this->seedApprovalConfigs($company);
                $master = $this->seedMaster($company, $branch);
                $projects = $this->seedProjects($company, $branch, $users, $master);
                $this->seedPeriods($company, $projects);
                $this->seedSchedulesAndCurves($projects);
                $opnames = $this->seedOpnames($projects, $users);
                $this->seedFieldData($company, $branch, $projects, $master, $users);
                $procurement = $this->seedProcurement($company, $branch, $projects, $master, $users);
                $this->seedInvoicesViaService($company, $branch, $projects, $opnames, $users);
                $this->seedManualCash($projects, $users);
                $this->seedDisplayRows($company, $branch, $projects, $master, $users, $procurement);
                $this->seedClosedProject($projects, $opnames, $users);
            });
        });
    }

    /**
     * Fondasi demo: company DEMO, branch JKT, sembilan user demo.
     *
     * Dibuat dalam konteks null (pola FoundationAdminSeeder) agar
     * user branch-null tidak tersaring BranchScope dan atribut
     * eksplisit tidak terisi-otomatis oleh HasCompanyBranch.
     *
     * @return array{company: Company, branch: Branch, users: array<string, User>}
     */
    private function seedFoundation(): array
    {
        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);

        return $context->runWith(null, null, null, function (): array {
            $company = $this->firstDemo(Company::class, ['code' => 'DEMO'], [
                'name' => 'PT Demo ManPro', 'is_active' => true,
            ]);
            $branch = $this->firstDemo(Branch::class, ['company_id' => $company->id, 'code' => 'JKT'], [
                'name' => 'Jakarta', 'is_active' => true,
            ]);
            $users = $this->seedUsers($company, $branch);

            return ['company' => $company, 'branch' => $branch, 'users' => $users];
        });
    }

    /**
     * User demo updateOrCreate per email *@manpro.local.
     *
     * Password: env('DEMO_SEEDER_PASSWORD', env('FOUNDATION_ADMIN_PASSWORD',
     * 'password')) — nilai kosong diperlakukan sebagai tidak diisi.
     * Peran kanonis disinkronkan; user non-Direksi menerima direct
     * permission subset PermissionCatalog sesuai domainnya (peran
     * kanonis hanya punya approvals.requests.approve).
     *
     * @return array<string, User>
     */
    private function seedUsers(Company $company, Branch $branch): array
    {
        $password = Hash::make($this->demoPassword());
        $specs = [
            'direksi' => ['Direksi Demo', 'direksi@manpro.local', 'Direksi', null],
            'pm' => ['Project Manager Demo', 'pm@manpro.local', 'Project Manager', null],
            'site' => ['Pelaksanaan Demo', 'site@manpro.local', 'Pelaksanaan/Site', $branch->id],
            'qc' => ['Quality Control Demo', 'qc@manpro.local', 'Quality Control', $branch->id],
            'hse' => ['K3 Demo', 'hse@manpro.local', 'K3', $branch->id],
            'logistik' => ['Logistik Demo', 'logistik@manpro.local', 'Logistik/Gudang', $branch->id],
            'keuangan' => ['Keuangan Demo', 'keuangan@manpro.local', 'Keuangan', null],
            'sdm' => ['SDM Demo', 'sdm@manpro.local', 'SDM Lapangan', $branch->id],
            'engineering' => ['Engineering Demo', 'engineering@manpro.local', 'Engineering', $branch->id],
        ];

        $users = [];
        foreach ($specs as $key => [$name, $email, $role, $branchId]) {
            $user = User::query()->withoutGlobalScope(BranchScope::class)->updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name, 'password' => $password,
                    'company_id' => $company->id, 'branch_id' => $branchId, 'is_active' => true,
                ],
            );
            $user->syncRoles([$role]);
            $permissions = $this->directPermissions()[$key] ?? [];
            if ($permissions !== []) {
                $user->givePermissionTo($permissions);
            }
            $users[$key] = $user;
        }

        return $users;
    }

    private function demoPassword(): string
    {
        $password = env('DEMO_SEEDER_PASSWORD');

        return filled($password)
            ? (string) $password
            : (string) (env('FOUNDATION_ADMIN_PASSWORD') ?: 'password');
    }

    /**
     * Direct permission subset per user demo non-Direksi; setiap
     * string persis dari PermissionCatalog.
     *
     * @return array<string, list<string>>
     */
    private function directPermissions(): array
    {
        return [
            'direksi' => [],
            'pm' => [
                'approvals.requests.submit', 'contract.projects.view', 'contract.projects.create', 'contract.projects.update',
                'contract.contracts.view', 'contract.contracts.create', 'contract.contracts.update',
                'contract.amendments.view', 'contract.amendments.create', 'contract.tenders.view', 'contract.tenders.create',
                'contract.tenders.update', 'engineering.rab-revisions.view', 'engineering.rab-revisions.create',
                'engineering.rab-revisions.update', 'engineering.rab-items.view', 'engineering.rab-items.create',
                'engineering.rab-items.update', 'engineering.schedule-tasks.view', 'engineering.schedule-tasks.create',
                'engineering.schedule-tasks.update', 'engineering.schedule-milestones.view', 'engineering.schedule-milestones.create',
                'engineering.schedule-milestones.update', 'engineering.schedule-dependencies.view',
                'engineering.schedule-dependencies.create', 'engineering.schedule-dependencies.update',
                'engineering.schedule-allocations.view', 'engineering.schedule-allocations.create',
                'engineering.schedule-allocations.update', 'engineering.schedule-curves.view', 'engineering.schedule-curves.generate',
                'field.daily-reports.view', 'field.daily-reports.create', 'field.daily-reports.update',
                'field.progress-entries.view', 'field.progress-entries.create', 'field.progress-entries.update',
                'field.opname-periods.view', 'field.opname-periods.create', 'field.opname-periods.update',
                'field.sync-conflicts.view', 'field.sync-conflicts.update', 'fieldhr.attendance.view',
                'fieldhr.payroll-entries.view', 'quality.quality-plans.view', 'quality.inspections.view',
                'quality.lab-tests.view', 'quality.non-conformances.view', 'hse.safety-inspections.view',
                'hse.incidents.view', 'hse.toolbox-meetings.view', 'finance.invoices.view', 'finance.invoices.create',
                'finance.invoices.update', 'finance.financial-transactions.view', 'finance.budget-actual.view',
                'reports.curve.view', 'reports.dashboard.view', 'reports.owner-report.view', 'reports.exports.create',
                'procurement.purchase-requests.view', 'procurement.purchase-orders.view', 'procurement.payables.view',
                'documents.attachments.manage', 'documents.transmittals.view', 'documents.transmittals.create',
                'documents.correspondences.view', 'documents.correspondences.create', 'notifications.notification-logs.view',
                'master.clients.view', 'master.suppliers.view', 'master.subcontractors.view', 'master.workers.view',
                'master.equipment.view', 'master.units.view', 'master.materials.view', 'master.work-items.view',
            ],
            'site' => [
                'approvals.requests.submit', 'contract.projects.view', 'field.daily-reports.view',
                'field.daily-reports.create', 'field.daily-reports.update', 'field.progress-entries.view',
                'field.progress-entries.create', 'field.progress-entries.update', 'field.opname-periods.view',
                'field.opname-periods.create', 'field.opname-periods.update', 'field.sync-conflicts.view',
                'field.sync-conflicts.update', 'fieldhr.attendance.view', 'fieldhr.attendance.create',
                'fieldhr.attendance.update', 'documents.attachments.manage', 'engineering.rab-items.view',
                'engineering.schedule-tasks.view', 'master.workers.view', 'master.equipment.view', 'reports.curve.view',
            ],
            'qc' => [
                'approvals.requests.submit', 'contract.projects.view', 'quality.quality-plans.view',
                'quality.quality-plans.create', 'quality.quality-plans.update', 'quality.inspections.view',
                'quality.inspections.create', 'quality.inspections.update', 'quality.lab-tests.view',
                'quality.lab-tests.create', 'quality.lab-tests.update', 'quality.non-conformances.view',
                'quality.non-conformances.create', 'quality.non-conformances.update', 'documents.attachments.manage',
                'field.daily-reports.view', 'field.progress-entries.view', 'field.opname-periods.view',
                'engineering.rab-items.view',
            ],
            'hse' => [
                'approvals.requests.submit', 'contract.projects.view', 'hse.safety-inspections.view',
                'hse.safety-inspections.create', 'hse.safety-inspections.update', 'hse.incidents.view',
                'hse.incidents.create', 'hse.incidents.update', 'hse.toolbox-meetings.view',
                'hse.toolbox-meetings.create', 'documents.attachments.manage', 'field.daily-reports.view',
            ],
            'logistik' => [
                'approvals.requests.submit', 'contract.projects.view', 'procurement.purchase-requests.view',
                'procurement.purchase-requests.create', 'procurement.purchase-requests.update',
                'procurement.material-approvals.view', 'procurement.material-approvals.create',
                'procurement.material-approvals.update', 'procurement.purchase-orders.view',
                'procurement.purchase-orders.create', 'procurement.purchase-orders.update',
                'procurement.stock-movements.view', 'procurement.stock-movements.create',
                'procurement.goods-receipts.view', 'procurement.goods-receipts.create', 'procurement.goods-receipts.update',
                'procurement.stock-opnames.view', 'procurement.stock-opnames.create', 'procurement.stock-opnames.update',
                'procurement.payables.view', 'master.materials.view', 'master.materials.create', 'master.materials.update',
                'master.suppliers.view', 'master.suppliers.create', 'master.suppliers.update',
                'documents.attachments.manage',
            ],
            'keuangan' => [
                'approvals.requests.submit', 'contract.projects.view', 'contract.contracts.view',
                'finance.financial-transactions.view', 'finance.financial-transactions.create', 'finance.invoices.view',
                'finance.invoices.create', 'finance.invoices.update', 'finance.budget-actual.view',
                'reports.curve.view', 'reports.dashboard.view', 'reports.owner-report.view', 'reports.exports.create',
                'notifications.accounting-exports.create', 'notifications.notification-logs.view',
                'procurement.payables.view', 'documents.attachments.manage', 'documents.transmittals.view',
                'documents.transmittals.create', 'documents.transmittals.update',
            ],
            'sdm' => [
                'approvals.requests.submit', 'contract.projects.view', 'fieldhr.attendance.view',
                'fieldhr.attendance.create', 'fieldhr.attendance.update', 'fieldhr.payroll-entries.view',
                'fieldhr.payroll-entries.create', 'master.workers.view', 'master.workers.create', 'master.workers.update',
                'documents.attachments.manage',
            ],
            'engineering' => [
                'approvals.requests.submit', 'contract.projects.view', 'contract.contracts.view',
                'engineering.rab-revisions.view', 'engineering.rab-revisions.create', 'engineering.rab-revisions.update',
                'engineering.rab-items.view', 'engineering.rab-items.create', 'engineering.rab-items.update',
                'engineering.schedule-tasks.view', 'engineering.schedule-tasks.create', 'engineering.schedule-tasks.update',
                'engineering.schedule-milestones.view', 'engineering.schedule-milestones.create',
                'engineering.schedule-milestones.update', 'engineering.schedule-dependencies.view',
                'engineering.schedule-dependencies.create', 'engineering.schedule-dependencies.update',
                'engineering.schedule-allocations.view', 'engineering.schedule-allocations.create',
                'engineering.schedule-allocations.update', 'engineering.schedule-curves.view',
                'engineering.schedule-curves.generate', 'documents.attachments.manage',
                'master.work-items.view', 'master.work-items.create', 'master.work-items.update',
                'master.work-item-categories.view', 'master.work-item-categories.create',
                'master.work-item-categories.update', 'master.materials.view', 'master.units.view',
                'field.progress-entries.view', 'field.opname-periods.view',
            ],
        ];
    }

    /**
     * Rantai approval level-company untuk invoice, rab_revision,
     * dan material_approval (satu langkah Direksi, pola test).
     */
    private function seedApprovalConfigs(Company $company): void
    {
        $config = app(ApprovalConfigService::class);
        $steps = [['role' => 'Direksi', 'label' => 'Direksi']];
        $config->seedDefault('invoice', (int) $company->id, $steps);
        $config->seedDefault('rab_revision', (int) $company->id, $steps);
        $config->seedDefault('material_approval', (int) $company->id, $steps);
    }

    /**
     * Master demo deterministik (factory dengan override FK penuh).
     *
     * @return array<string, mixed>
     */
    private function seedMaster(Company $company, Branch $branch): array
    {
        $base = ['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => true];
        $clients = $this->seedMasterList(Client::class, $base, [
            ['code' => 'CLI-DEMO-01', 'name' => 'PT Klien Demo Satu'],
            ['code' => 'CLI-DEMO-02', 'name' => 'PT Klien Demo Dua'],
        ]);
        $suppliers = $this->seedMasterList(Supplier::class, $base, [
            ['code' => 'SUP-DEMO-01', 'name' => 'PT Supplier Demo Satu', 'tax_id' => '01.000.000.1-000.000'],
            ['code' => 'SUP-DEMO-02', 'name' => 'PT Supplier Demo Dua', 'tax_id' => '01.000.000.2-000.000'],
        ]);
        $subcontractors = $this->seedMasterList(Subcontractor::class, $base, [
            ['code' => 'SUB-DEMO-01', 'name' => 'PT Subkon Demo Satu', 'specialization' => 'Struktur'],
            ['code' => 'SUB-DEMO-02', 'name' => 'PT Subkon Demo Dua', 'specialization' => 'Finishing'],
        ]);
        $workers = $this->seedMasterList(Worker::class, $base, [
            ['code' => 'WRK-DEMO-01', 'name' => 'Pekerja Demo Satu', 'trade' => 'Tukang', 'phone' => '081100000001'],
            ['code' => 'WRK-DEMO-02', 'name' => 'Pekerja Demo Dua', 'trade' => 'Kenek', 'phone' => '081100000002'],
            ['code' => 'WRK-DEMO-03', 'name' => 'Pekerja Demo Tiga', 'trade' => 'Tukang Besi', 'phone' => '081100000003'],
            ['code' => 'WRK-DEMO-04', 'name' => 'Pekerja Demo Empat', 'trade' => 'Operator', 'phone' => '081100000004'],
            ['code' => 'WRK-DEMO-05', 'name' => 'Pekerja Demo Lima', 'trade' => 'Mandor', 'phone' => '081100000005'],
        ]);
        $equipment = $this->seedMasterList(Equipment::class, $base, [
            ['code' => 'EQP-DEMO-01', 'name' => 'Excavator Demo', 'category' => 'Berat'],
            ['code' => 'EQP-DEMO-02', 'name' => 'Crane Demo', 'category' => 'Berat'],
            ['code' => 'EQP-DEMO-03', 'name' => 'Mixer Demo', 'category' => 'Ringan'],
        ]);
        $units = [
            'm2' => $this->firstDemo(Unit::class, ['company_id' => $company->id, 'symbol' => 'M2'], [...$base, 'name' => 'Meter Persegi']),
            'm3' => $this->firstDemo(Unit::class, ['company_id' => $company->id, 'symbol' => 'M3'], [...$base, 'name' => 'Meter Kubik']),
            'kg' => $this->firstDemo(Unit::class, ['company_id' => $company->id, 'symbol' => 'KG'], [...$base, 'name' => 'Kilogram']),
        ];
        $materialCategories = [
            'struktur' => $this->firstDemo(MaterialCategory::class, ['company_id' => $company->id, 'name' => 'Struktur Demo'], $base),
            'finishing' => $this->firstDemo(MaterialCategory::class, ['company_id' => $company->id, 'name' => 'Finishing Demo'], $base),
        ];
        $materials = $this->seedMaterials($base, $materialCategories, $units);
        $workItemCategories = [
            'struktur' => $this->firstDemo(WorkItemCategory::class, ['company_id' => $company->id, 'name' => 'Struktur Demo'], $base),
            'arsitektur' => $this->firstDemo(WorkItemCategory::class, ['company_id' => $company->id, 'name' => 'Arsitektur Demo'], $base),
            'mep' => $this->firstDemo(WorkItemCategory::class, ['company_id' => $company->id, 'name' => 'MEP Demo'], $base),
        ];
        $workItems = $this->seedWorkItems($base, $workItemCategories, $units);

        return [
            'clients' => $clients, 'suppliers' => $suppliers, 'subcontractors' => $subcontractors,
            'workers' => $workers, 'equipment' => $equipment, 'units' => $units,
            'materials' => $materials, 'workItems' => $workItems,
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $base
     * @param  list<array<string, mixed>>  $specs
     * @return list<Model>
     */
    private function seedMasterList(string $modelClass, array $base, array $specs): array
    {
        $models = [];
        foreach ($specs as $spec) {
            $lookup = ['company_id' => $base['company_id'], 'code' => $spec['code']];
            $models[] = $this->firstDemo($modelClass, $lookup, [...$base, ...$spec]);
        }

        return $models;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, Model>  $categories
     * @param  array<string, Model>  $units
     * @return list<Model>
     */
    private function seedMaterials(array $base, array $categories, array $units): array
    {
        $specs = [
            ['code' => 'MAT-DEMO-01', 'name' => 'Semen Demo', 'category' => 'struktur', 'unit' => 'kg', 'is_critical' => true],
            ['code' => 'MAT-DEMO-02', 'name' => 'Beton Demo', 'category' => 'struktur', 'unit' => 'm3', 'is_critical' => true],
            ['code' => 'MAT-DEMO-03', 'name' => 'Besi Demo', 'category' => 'struktur', 'unit' => 'kg', 'is_critical' => false],
            ['code' => 'MAT-DEMO-04', 'name' => 'Pasir Demo', 'category' => 'struktur', 'unit' => 'm3', 'is_critical' => false],
            ['code' => 'MAT-DEMO-05', 'name' => 'Keramik Demo', 'category' => 'finishing', 'unit' => 'm2', 'is_critical' => false],
            ['code' => 'MAT-DEMO-06', 'name' => 'Cat Demo', 'category' => 'finishing', 'unit' => 'kg', 'is_critical' => false],
        ];
        $models = [];
        foreach ($specs as $spec) {
            $models[] = $this->firstDemo(
                Material::class,
                ['company_id' => $base['company_id'], 'code' => $spec['code']],
                [...$base, 'name' => $spec['name'], 'category_id' => $categories[$spec['category']]->id,
                    'unit_id' => $units[$spec['unit']]->id, 'specification' => 'Demo '.$spec['code'], 'is_critical' => $spec['is_critical']],
            );
        }

        return $models;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, Model>  $categories
     * @param  array<string, Model>  $units
     * @return list<Model>
     */
    private function seedWorkItems(array $base, array $categories, array $units): array
    {
        $specs = [
            ['code' => 'WI-DEMO-01', 'name' => 'Pekerjaan Struktur Demo', 'category' => 'struktur', 'unit' => 'm3'],
            ['code' => 'WI-DEMO-02', 'name' => 'Pengecoran Demo', 'category' => 'struktur', 'unit' => 'm3'],
            ['code' => 'WI-DEMO-03', 'name' => 'Pekerjaan Lantai Demo', 'category' => 'arsitektur', 'unit' => 'm2'],
            ['code' => 'WI-DEMO-04', 'name' => 'Finishing Demo', 'category' => 'arsitektur', 'unit' => 'm2'],
        ];
        $models = [];
        foreach ($specs as $spec) {
            $models[] = $this->firstDemo(
                WorkItem::class,
                ['company_id' => $base['company_id'], 'code' => $spec['code']],
                [...$base, 'name' => $spec['name'], 'category_id' => $categories[$spec['category']]->id,
                    'unit_id' => $units[$spec['unit']]->id, 'specification' => 'Demo '.$spec['code'], 'currency_code' => 'IDR'],
            );
        }
        $this->firstDemo(AhspLine::class, ['work_item_id' => $models[0]->id, 'name' => 'Semen AHSP Demo'], [
            'coefficient' => '1.0000', 'unit_id' => $units['kg']->id, 'unit_price' => '100000.00',
        ]);
        $this->firstDemo(AhspLine::class, ['work_item_id' => $models[0]->id, 'name' => 'Pasir AHSP Demo'], [
            'coefficient' => '0.5000', 'unit_id' => $units['m3']->id, 'unit_price' => '250000.00',
        ]);

        return $models;
    }

    /**
     * Spesifikasi empat proyek demo.
     *
     * @return list<array<string, mixed>>
     */
    private function projectSpecs(): array
    {
        $items001 = [
            ['code' => 'A001', 'name' => 'Item Demo A', 'volume' => '100.0000', 'unit_price' => '62500000.00', 'weight' => '50.0000', 'work' => 0, 'unit' => 'm3'],
            ['code' => 'B001', 'name' => 'Item Demo B', 'volume' => '100.0000', 'unit_price' => '62500000.00', 'weight' => '50.0000', 'work' => 2, 'unit' => 'm2'],
        ];
        $items002 = [
            ['code' => 'A001', 'name' => 'Item Demo A', 'volume' => '100.0000', 'unit_price' => '32000000.00', 'weight' => '40.0000', 'work' => 0, 'unit' => 'm3'],
            ['code' => 'B001', 'name' => 'Item Demo B', 'volume' => '100.0000', 'unit_price' => '48000000.00', 'weight' => '60.0000', 'work' => 2, 'unit' => 'm2'],
        ];
        $items003 = $items002;
        $items004 = [
            ['code' => 'A001', 'name' => 'Item Demo A', 'volume' => '100.0000', 'unit_price' => '30000000.00', 'weight' => '60.0000', 'work' => 0, 'unit' => 'm3'],
            ['code' => 'B001', 'name' => 'Item Demo B', 'volume' => '100.0000', 'unit_price' => '20000000.00', 'weight' => '40.0000', 'work' => 2, 'unit' => 'm2'],
        ];

        return [
            ['code' => 'DEMO-001', 'name' => 'Proyek Demo On Track', 'client' => 0, 'start' => -60, 'end' => 120, 'status' => Project::STATUS_ACTIVE, 'contract' => 'DEMO-KTR-001', 'value' => '12000000000.00', 'estimated' => '12500000000.00', 'items' => $items001],
            ['code' => 'DEMO-002', 'name' => 'Proyek Demo Terlambat', 'client' => 1, 'start' => -90, 'end' => 30, 'status' => Project::STATUS_ACTIVE, 'contract' => 'DEMO-KTR-002', 'value' => '8000000000.00', 'estimated' => '8000000000.00', 'items' => $items002],
            ['code' => 'DEMO-003', 'name' => 'Proyek Demo Baru Mulai', 'client' => 0, 'start' => -7, 'end' => 173, 'status' => Project::STATUS_ACTIVE, 'contract' => 'DEMO-KTR-003', 'value' => '8000000000.00', 'estimated' => '8000000000.00', 'items' => $items003],
            ['code' => 'DEMO-004', 'name' => 'Proyek Demo Selesai', 'client' => 1, 'start' => -240, 'end' => -60, 'status' => Project::STATUS_CLOSED, 'contract' => 'DEMO-KTR-004', 'value' => '5000000000.00', 'estimated' => '5000000000.00', 'items' => $items004],
        ];
    }

    /**
     * Proyek + kontrak + revisi Approved #1 + item berbobot 100
     * per proyek; DEMO-001 amendment Approved, DEMO-002 revisi
     * Draft #2 (pending approval menyusul di seedOpnames).
     *
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $master
     * @return array<string, array{project: Project, contract: Contract, revision: RabRevision, items: list<RabItem>}>
     */
    private function seedProjects(Company $company, Branch $branch, array $users, array $master): array
    {
        $projects = [];
        foreach ($this->projectSpecs() as $spec) {
            $client = $master['clients'][$spec['client']];
            $project = $this->firstDemo(Project::class, ['company_id' => $company->id, 'code' => $spec['code']], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'name' => $spec['name'],
                'client_id' => $client->id, 'project_manager_id' => $users['pm']->id,
                'estimated_value' => $spec['estimated'], 'currency_code' => 'IDR',
                'start_date' => $this->dateAt($spec['start']), 'end_date' => $this->dateAt($spec['end']), 'status' => $spec['status'],
            ]);
            $contract = $this->firstDemo(Contract::class, ['number' => $spec['contract']], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'value' => $spec['value'], 'currency_code' => 'IDR',
                'start_date' => $this->dateAt($spec['start']), 'end_date' => $this->dateAt($spec['end']),
                'retention_percent' => '5.00',
                'retention_release_schedule' => [['stage' => 'PHO', 'percent' => '2.00', 'conditions' => []], ['stage' => 'FHO', 'percent' => '3.00', 'conditions' => []]],
                'payment_term_days' => 30, 'status' => Contract::STATUS_ACTIVE,
            ]);
            $revision = $this->firstDemo(RabRevision::class, ['project_id' => $project->id, 'revision_number' => 1], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'contract_id' => $contract->id, 'title' => 'RAB Demo '.$spec['code'],
                'status' => RabRevision::STATUS_APPROVED, 'approved_by' => $users['direksi']->id,
                'approved_at' => Carbon::now()->addDays($spec['start'] + 5)->setTime(9, 0)->toDateTimeString(),
            ]);
            $items = $this->seedRabItems($company, $branch, $project, $revision, $spec['items'], $master);
            if ($spec['code'] === 'DEMO-001') {
                $this->seedDemo001Amendment($company, $branch, $contract, $revision);
            }
            if ($spec['code'] === 'DEMO-002') {
                $this->seedDemo002DraftRevision($company, $branch, $project, $contract, $spec['items'], $master, $users);
            }
            $projects[$spec['code']] = ['project' => $project, 'contract' => $contract, 'revision' => $revision, 'items' => $items];
        }

        return $projects;
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, mixed>  $master
     * @return list<RabItem>
     */
    private function seedRabItems(Company $company, Branch $branch, Project $project, RabRevision $revision, array $specs, array $master): array
    {
        $items = [];
        foreach ($specs as $spec) {
            $items[] = $this->firstDemo(RabItem::class, ['rab_revision_id' => $revision->id, 'code' => $spec['code']], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
                'work_item_id' => $master['workItems'][$spec['work']]->id,
                'name' => $spec['name'], 'specification' => 'Item demo '.$spec['code'],
                'unit_id' => $master['units'][$spec['unit']]->id,
                'volume' => $spec['volume'], 'unit_price' => $spec['unit_price'], 'currency_code' => 'IDR',
                'weight_percent' => $spec['weight'],
            ]);
        }

        return $items;
    }

    private function seedDemo001Amendment(Company $company, Branch $branch, Contract $contract, RabRevision $revision): void
    {
        $this->firstDemo(ContractAmendment::class, ['number' => 'DEMO-AMEND-001'], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'contract_id' => $contract->id,
            'source_rab_revision_id' => $revision->id, 'rab_revision_id' => null,
            'title' => 'Amendment Demo DEMO-001', 'reason' => 'Penambahan nilai kontrak demo',
            'effective_date' => $this->dateAt(-30), 'change_amount' => '500000000.00',
            'status' => ContractAmendment::STATUS_APPROVED,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $itemSpecs
     * @param  array<string, mixed>  $master
     * @param  array<string, User>  $users
     */
    private function seedDemo002DraftRevision(Company $company, Branch $branch, Project $project, Contract $contract, array $itemSpecs, array $master, array $users): void
    {
        $revision = $this->firstDemo(RabRevision::class, ['project_id' => $project->id, 'revision_number' => 2], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'contract_id' => $contract->id, 'title' => 'RAB Demo Revisi 2 DEMO-002',
            'status' => RabRevision::STATUS_DRAFT,
        ]);
        $this->seedRabItems($company, $branch, $project, $revision, $itemSpecs, $master);
        $this->ensurePendingApproval(RabRevision::class, (int) $revision->id, 'rab_revision', $users['pm']);
    }

    /**
     * Periode Open dari bulan mulai proyek sampai bulan berjalan
     * untuk setiap proyek — prasyarat ensureOpen InvoiceService.
     *
     * @param  array<string, array{project: Project}>  $projects
     */
    private function seedPeriods(Company $company, array $projects): void
    {
        foreach ($projects as $data) {
            $project = $data['project'];
            $cursor = Carbon::parse($project->start_date)->startOfMonth();
            $last = Carbon::now()->copy()->startOfMonth();
            while ($cursor->lte($last)) {
                $this->firstDemo(ProjectPeriod::class, [
                    'project_id' => $project->id, 'year' => (int) $cursor->format('Y'), 'month' => (int) $cursor->format('n'),
                ], ['company_id' => $company->id, 'branch_id' => $project->branch_id, 'status' => ProjectPeriod::STATUS_OPEN]);
                $cursor->addMonth();
            }
        }
    }

    /**
     * @param  array<string, array{project: Project, revision: RabRevision}>  $projects
     */
    private function seedSchedulesAndCurves(array $projects): void
    {
        $taskSpecs = [
            'DEMO-001' => [[-60, -10], [-9, 60]],
            'DEMO-002' => [[-90, -20], [-19, 30]],
            'DEMO-003' => [[-7, 40], [41, 100]],
            'DEMO-004' => [[-240, -120], [-119, -60]],
        ];
        $curveSpecs = [
            'DEMO-001' => [[-60, '10.000000', '10.000000'], [-30, '10.000000', '20.000000'], [-5, '10.000000', '30.000000'], [30, '20.000000', '50.000000'], [90, '50.000000', '100.000000']],
            'DEMO-002' => [[-60, '8.000000', '8.000000'], [-30, '10.000000', '18.000000'], [-2, '10.000000', '28.000000'], [10, '22.000000', '50.000000'], [30, '50.000000', '100.000000']],
            'DEMO-003' => [[-3, '5.000000', '5.000000'], [30, '15.000000', '20.000000'], [90, '30.000000', '50.000000'], [150, '50.000000', '100.000000']],
            'DEMO-004' => [[-200, '20.000000', '20.000000'], [-120, '40.000000', '60.000000'], [-60, '40.000000', '100.000000']],
        ];
        foreach ($projects as $code => $data) {
            $tasks = $this->seedScheduleTasks($data['project'], $data['revision'], $taskSpecs[$code]);
            $this->seedCurvePoints($data['project'], $data['revision'], $curveSpecs[$code]);
            $this->firstDemo(ScheduleTaskDependency::class, [
                'predecessor_task_id' => $tasks[0]->id, 'successor_task_id' => $tasks[1]->id, 'type' => ScheduleTaskDependency::TYPE_FS,
            ], [
                'company_id' => $data['project']->company_id, 'branch_id' => $data['project']->branch_id,
                'project_id' => $data['project']->id, 'lag_days' => 0,
            ]);
        }
    }

    /**
     * @param  list<array{int, int}>  $ranges
     * @return list<ScheduleTask>
     */
    private function seedScheduleTasks(Project $project, RabRevision $revision, array $ranges): array
    {
        $tasks = [];
        foreach ($ranges as $index => [$start, $end]) {
            $code = 'T0'.($index + 1);
            $tasks[] = $this->firstDemo(ScheduleTask::class, ['project_id' => $project->id, 'code' => $code], [
                'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
                'rab_revision_id' => $revision->id, 'name' => 'Tugas Demo '.$code,
                'description' => 'Tugas demo '.$project->code.' '.$code,
                'planned_start_date' => $this->dateAt($start), 'planned_end_date' => $this->dateAt($end),
                'duration_days' => Carbon::parse($this->dateAt($start))->diffInDays(Carbon::parse($this->dateAt($end))) + 1,
                'status' => ScheduleTask::STATUS_PLANNED,
            ]);
        }
        $this->firstDemo(ScheduleMilestone::class, ['project_id' => $project->id, 'code' => 'M01'], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'schedule_task_id' => $tasks[0]->id, 'name' => 'Milestone Demo '.$project->code,
            'planned_date' => $this->dateAt($ranges[0][1]), 'description' => 'Milestone demo '.$project->code,
        ]);

        return $tasks;
    }

    /**
     * Kurva-S rencana: query-delete per revisi lalu create ulang
     * (model immutable; jangan update).
     *
     * @param  list<array{int, string, string}>  $points
     */
    private function seedCurvePoints(Project $project, RabRevision $revision, array $points): void
    {
        ScheduleCurvePoint::query()->where('rab_revision_id', $revision->id)->delete();
        foreach ($points as [$offset, $daily, $cumulative]) {
            ScheduleCurvePoint::create([
                'company_id' => (int) $project->company_id,
                'branch_id' => $project->branch_id !== null ? (int) $project->branch_id : null,
                'project_id' => (int) $project->id, 'rab_revision_id' => (int) $revision->id,
                'curve_date' => $this->dateAt($offset),
                'daily_weight_percent' => $daily, 'cumulative_weight_percent' => $cumulative,
            ]);
        }
    }

    /**
     * Opname + progres per proyek (pola TahapDelapan
     * makeApprovedOpname): DEMO-001 dua Approved (A40 lalu B20
     * -> aktual 30%), DEMO-002 satu Approved basi (A20 ->
     * aktual 8%), DEMO-003 Draft (0%), DEMO-004 final Approved
     * 100%.
     *
     * @param  array<string, array{project: Project, items: list<RabItem>}>  $projects
     * @param  array<string, User>  $users
     * @return array<string, list<OpnamePeriod>>
     */
    private function seedOpnames(array $projects, array $users): array
    {
        $site = $users['site'];
        $opnames = [];
        $opnames['DEMO-001'] = [
            $this->makeOpname($projects['DEMO-001'], $site, 'DEMO-OPN-001-1', -55, -25, OpnamePeriod::STATUS_APPROVED, [
                [$projects['DEMO-001']['items'][0], '40.0000', '40.0000'],
            ], $users),
            $this->makeOpname($projects['DEMO-001'], $site, 'DEMO-OPN-001-2', -24, -5, OpnamePeriod::STATUS_APPROVED, [
                [$projects['DEMO-001']['items'][1], '20.0000', '20.0000'],
            ], $users),
        ];
        $opnames['DEMO-002'] = [
            $this->makeOpname($projects['DEMO-002'], $site, 'DEMO-OPN-002-1', -70, -40, OpnamePeriod::STATUS_APPROVED, [
                [$projects['DEMO-002']['items'][0], '20.0000', '20.0000'],
            ], $users),
        ];
        $opnames['DEMO-003'] = [
            $this->makeOpname($projects['DEMO-003'], $site, 'DEMO-OPN-003-1', -7, -1, OpnamePeriod::STATUS_DRAFT, [
                [$projects['DEMO-003']['items'][0], '0.0000', '0.0000'],
            ], $users),
        ];
        $opnames['DEMO-004'] = [
            $this->makeOpname($projects['DEMO-004'], $site, 'DEMO-OPN-004-FINAL', -70, -60, OpnamePeriod::STATUS_APPROVED, [
                [$projects['DEMO-004']['items'][0], '100.0000', '100.0000'],
                [$projects['DEMO-004']['items'][1], '100.0000', '100.0000'],
            ], $users),
        ];

        return $opnames;
    }

    /**
     * @param  array{project: Project, items: list<RabItem>}  $data
     * @param  list<array{RabItem, string, string}>  $entries
     * @param  array<string, User>  $users
     */
    private function makeOpname(array $data, User $actor, string $number, int $start, int $end, string $status, array $entries, array $users): OpnamePeriod
    {
        $project = $data['project'];
        $approved = $status === OpnamePeriod::STATUS_APPROVED;
        /** @var OpnamePeriod $opname */
        $opname = $this->firstDemo(OpnamePeriod::class, ['number' => $number], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'period_type' => OpnamePeriod::PERIOD_TYPE_MONTHLY,
            'period_start' => $this->dateAt($start), 'period_end' => $this->dateAt($end), 'status' => $status,
            'submitted_by' => $approved ? $actor->id : null,
            'submitted_at' => $approved ? Carbon::now()->addDays($end)->setTime(10, 0)->toDateTimeString() : null,
            'approved_by' => $approved ? $users['direksi']->id : null,
            'approved_at' => $approved ? Carbon::now()->addDays($end)->setTime(11, 0)->toDateTimeString() : null,
        ]);
        $daily = $this->firstDemo(DailyReport::class, ['project_id' => $project->id, 'work_summary' => 'Pekerjaan demo '.$number], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'report_date' => $this->dateAt($start),
            'reported_by' => $actor->id, 'status' => DailyReport::STATUS_DRAFT,
            'weather' => 'Cerah',
        ]);
        foreach ($entries as [$item, $periodVolume, $cumulativeVolume]) {
            $this->firstDemo(ProgressEntry::class, ['opname_period_id' => $opname->id, 'rab_item_id' => $item->id], [
                'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
                'daily_report_id' => $daily->id, 'measured_by' => $actor->id,
                'progress_date' => $this->dateAt($start), 'period_volume' => $periodVolume,
                'cumulative_volume' => $cumulativeVolume, 'status' => $status,
            ]);
        }

        return $opname;
    }

    /**
     * Lapangan tambahan: laporan harian, manpower, equipment,
     * attendance, dan satu konflik sinkronisasi Open.
     *
     * @param  array<string, array{project: Project}>  $projects
     * @param  array<string, mixed>  $master
     * @param  array<string, User>  $users
     */
    private function seedFieldData(Company $company, Branch $branch, array $projects, array $master, array $users): void
    {
        $report001 = $this->seedDailyReport($projects['DEMO-001']['project'], $users['site'], -10, 'Laporan lapangan demo DEMO-001');
        $report002 = $this->seedDailyReport($projects['DEMO-002']['project'], $users['site'], -15, 'Laporan lapangan demo DEMO-002');
        foreach ([[$report001, $master['workers'][0]], [$report002, $master['workers'][2]]] as [$report, $worker]) {
            $this->firstDemo(ManpowerEntry::class, ['daily_report_id' => $report->id, 'worker_id' => $worker->id], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'headcount' => 1, 'trade' => $worker->trade,
            ]);
        }
        $this->firstDemo(EquipmentEntry::class, ['daily_report_id' => $report001->id, 'equipment_id' => $master['equipment'][0]->id], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'operating_hours' => '6.50', 'notes' => 'DEMO-EQP-ENTRY-001',
        ]);
        $attendanceSpecs = [
            [$projects['DEMO-001']['project'], $master['workers'][0], -2, 'DEMO-ATT-001-1'],
            [$projects['DEMO-001']['project'], $master['workers'][1], -2, 'DEMO-ATT-001-2'],
            [$projects['DEMO-003']['project'], $master['workers'][2], -1, 'DEMO-ATT-003-1'],
        ];
        foreach ($attendanceSpecs as [$project, $worker, $offset, $note]) {
            $this->firstDemo(Attendance::class, [
                'project_id' => $project->id, 'worker_id' => $worker->id, 'notes' => $note,
            ], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'headcount' => 1,
                'work_date' => $this->dateAt($offset),
                'status' => Attendance::STATUS_PRESENT, 'recorded_by' => $users['sdm']->id,
            ]);
        }
        $this->firstDemo(FieldSyncConflict::class, [
            'company_id' => $company->id, 'client_uuid' => '11111111-1111-4111-8111-111111111111',
        ], [
            'branch_id' => $branch->id, 'project_id' => $projects['DEMO-001']['project']->id,
            'actor_id' => $users['site']->id, 'reason_code' => 'PERIOD_CLOSED',
            'payload' => ['demo' => true, 'entity' => 'progress_entry'], 'status' => FieldSyncConflict::STATUS_OPEN,
        ]);
    }

    private function seedDailyReport(Project $project, User $actor, int $offset, string $summary): DailyReport
    {
        /** @var DailyReport $report */
        $report = $this->firstDemo(DailyReport::class, ['project_id' => $project->id, 'work_summary' => $summary], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id,
            'report_date' => $this->dateAt($offset),
            'reported_by' => $actor->id, 'status' => DailyReport::STATUS_DRAFT,
            'weather' => 'Cerah',
        ]);

        return $report;
    }

    /**
     * Procurement/intake DEMO-001 berantai (factory override
     * penuh, nomor deterministik DEMO-*).
     *
     * @param  array<string, array{project: Project, contract: Contract, items: list<RabItem>}>  $projects
     * @param  array<string, mixed>  $master
     * @param  array<string, User>  $users
     * @return array<string, Model>
     */
    private function seedProcurement(Company $company, Branch $branch, array $projects, array $master, array $users): array
    {
        $data = $projects['DEMO-001'];
        $project = $data['project'];
        $itemA = $data['items'][0];
        $logistik = $users['logistik'];
        $material = $master['materials'][0];
        $base = ['company_id' => $company->id, 'branch_id' => $branch->id];

        $request = $this->firstDemo(PurchaseRequest::class, ['number' => 'DEMO-PR-001'], [
            ...$base, 'project_id' => $project->id, 'status' => PurchaseRequest::STATUS_SUBMITTED,
            'requested_by' => $logistik->id,
            'submitted_at' => Carbon::now()->addDays(-20)->toDateTimeString(), 'notes' => 'DEMO-PR-001',
        ]);
        $requestLine = $this->firstDemo(PurchaseRequestLine::class, [
            'purchase_request_id' => $request->id, 'material_id' => $material->id,
        ], [
            ...$base, 'rab_item_id' => $itemA->id, 'unit_id' => $material->unit_id,
            'quantity' => '1000.0000', 'required_date' => $this->dateAt(-10), 'notes' => 'DEMO-PRL-001',
        ]);
        $poMaterial = $this->firstDemo(PurchaseOrder::class, ['number' => 'DEMO-PO-001'], [
            ...$base, 'project_id' => $project->id, 'contract_id' => $data['contract']->id,
            'type' => PurchaseOrder::TYPE_MATERIAL, 'supplier_id' => $master['suppliers'][0]->id,
            'subcontractor_id' => null, 'status' => PurchaseOrder::STATUS_ISSUED, 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'order_date' => $this->dateAt(-18),
            'issued_by' => $users['pm']->id, 'issued_at' => Carbon::now()->addDays(-18)->toDateTimeString(),
        ]);
        $poLineMaterial = $this->firstDemo(PurchaseOrderLine::class, [
            'purchase_order_id' => $poMaterial->id, 'rab_item_id' => $itemA->id,
        ], [
            ...$base, 'material_id' => $material->id, 'purchase_request_line_id' => $requestLine->id,
            'unit_id' => $material->unit_id, 'quantity' => '1000.0000', 'unit_price' => '100000.00',
            'received_quantity' => '800.0000', 'certified_quantity' => '0.0000',
        ]);
        $goodsReceipt = $this->firstDemo(GoodsReceipt::class, ['number' => 'DEMO-GR-001'], [
            ...$base, 'project_id' => $project->id, 'purchase_order_id' => $poMaterial->id,
            'status' => GoodsReceipt::STATUS_CONFIRMED, 'received_date' => $this->dateAt(-15),
            'delivery_note_no' => 'DEMO-SJ-001', 'confirmed_by' => $logistik->id,
            'confirmed_at' => Carbon::now()->addDays(-15)->toDateTimeString(),
        ]);
        $goodsReceiptLine = $this->firstDemo(GoodsReceiptLine::class, [
            'goods_receipt_id' => $goodsReceipt->id, 'purchase_order_line_id' => $poLineMaterial->id,
        ], [...$base, 'quantity' => '800.0000']);
        $this->seedStockMovements($base, $project, $itemA, $material, $poLineMaterial, $goodsReceiptLine, $users);
        $stockOpname = $this->seedStockOpname($base, $project, $itemA, $material);
        $materialApproval = $this->firstDemo(MaterialApproval::class, [
            'project_id' => $project->id, 'notes' => 'DEMO-MATAPPR-001',
        ], [
            ...$base, 'material_id' => $material->id, 'rab_item_id' => $itemA->id,
            'purchase_request_line_id' => $requestLine->id, 'status' => MaterialApproval::STATUS_SUBMITTED,
        ]);
        $this->ensurePendingApproval(MaterialApproval::class, (int) $materialApproval->id, 'material_approval', $logistik);
        [$poSubkon, $poLineSubkon] = $this->seedSubcontractorPo($base, $project, $data['contract'], $itemA, $master, $users);
        $payableSupplier = $this->seedPayables($base, $project, $itemA, $poLineMaterial, $goodsReceiptLine, $poLineSubkon, $master);
        $payroll = $this->firstDemo(PayrollEntry::class, ['number' => 'DEMO-PAYROLL-001'], [
            ...$base, 'project_id' => $project->id, 'worker_id' => $master['workers'][0]->id,
            'rab_item_id' => $itemA->id, 'period_start' => $this->dateAt(-30), 'period_end' => $this->dateAt(-1),
            'amount' => '15000000.00', 'currency_code' => 'IDR', 'recorded_by' => $users['sdm']->id,
            'notes' => 'DEMO-PAYROLL-001',
        ]);

        return [
            'materialApproval' => $materialApproval, 'payableSupplier' => $payableSupplier,
            'poSubkon' => $poSubkon, 'payroll' => $payroll, 'stockOpname' => $stockOpname,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, User>  $users
     */
    private function seedStockMovements(array $base, Project $project, RabItem $itemA, Model $material, Model $poLine, Model $grLine, array $users): void
    {
        $this->firstDemo(StockMovement::class, ['notes' => 'DEMO-STOCK-IN-001'], [
            ...$base, 'project_id' => $project->id, 'material_id' => $material->id, 'rab_item_id' => $itemA->id,
            'type' => StockMovement::TYPE_IN, 'quantity' => '800.0000', 'unit_cost' => '100000.0000',
            'currency_code' => 'IDR', 'movement_date' => $this->dateAt(-15),
            'source_type' => GoodsReceiptLine::class, 'source_id' => $grLine->id,
            'purchase_order_line_id' => $poLine->id, 'goods_receipt_line_id' => $grLine->id,
            'created_by' => $users['logistik']->id,
        ]);
        $this->firstDemo(StockMovement::class, ['notes' => 'DEMO-STOCK-OUT-001'], [
            ...$base, 'project_id' => $project->id, 'material_id' => $material->id, 'rab_item_id' => $itemA->id,
            'type' => StockMovement::TYPE_OUT, 'quantity' => '200.0000', 'unit_cost' => '100000.0000',
            'currency_code' => 'IDR', 'movement_date' => $this->dateAt(-10),
            'created_by' => $users['site']->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $base
     */
    private function seedStockOpname(array $base, Project $project, RabItem $itemA, Model $material): StockOpname
    {
        /** @var StockOpname $opname */
        $opname = $this->firstDemo(StockOpname::class, ['notes' => 'DEMO-STOCKOPNAME-001'], [
            ...$base, 'project_id' => $project->id, 'opname_date' => $this->dateAt(-9),
            'status' => StockOpname::STATUS_DRAFT,
        ]);
        $this->firstDemo(StockOpnameLine::class, [
            'stock_opname_id' => $opname->id, 'material_id' => $material->id, 'rab_item_id' => $itemA->id,
        ], [...$base, 'currency_code' => 'IDR', 'counted_quantity' => '600.0000', 'system_quantity' => '600.0000']);

        return $opname;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $master
     * @param  array<string, User>  $users
     * @return array{PurchaseOrder, PurchaseOrderLine}
     */
    private function seedSubcontractorPo(array $base, Project $project, Contract $contract, RabItem $itemA, array $master, array $users): array
    {
        $po = $this->firstDemo(PurchaseOrder::class, ['number' => 'DEMO-PO-SUB-001'], [
            ...$base, 'project_id' => $project->id, 'contract_id' => $contract->id,
            'type' => PurchaseOrder::TYPE_SUBCONTRACTOR, 'supplier_id' => null,
            'subcontractor_id' => $master['subcontractors'][0]->id,
            'status' => PurchaseOrder::STATUS_ISSUED, 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'order_date' => $this->dateAt(-20),
            'issued_by' => $users['pm']->id, 'issued_at' => Carbon::now()->addDays(-20)->toDateTimeString(),
        ]);
        $line = $this->firstDemo(PurchaseOrderLine::class, [
            'purchase_order_id' => $po->id, 'rab_item_id' => $itemA->id,
        ], [
            ...$base, 'material_id' => null, 'purchase_request_line_id' => null,
            'unit_id' => $itemA->unit_id, 'quantity' => '5.0000', 'unit_price' => '30000000.00',
            'received_quantity' => '0.0000', 'certified_quantity' => '0.0000',
        ]);
        /** @var PurchaseOrder $po */
        /** @var PurchaseOrderLine $line */

        return [$po, $line];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $master
     */
    private function seedPayables(array $base, Project $project, RabItem $itemA, Model $poLineMaterial, Model $grLine, Model $poLineSubkon, array $master): Payable
    {
        /** @var Payable $supplier */
        $supplier = $this->firstDemo(Payable::class, [
            'purchase_order_line_id' => $poLineMaterial->id, 'goods_receipt_line_id' => $grLine->id,
        ], [
            ...$base, 'project_id' => $project->id, 'purchase_order_id' => $poLineMaterial->purchase_order_id,
            'supplier_id' => $master['suppliers'][0]->id, 'subcontractor_id' => null,
            'rab_item_id' => $itemA->id, 'quantity' => '800.0000', 'unit_price' => '100000.00',
            'currency_code' => 'IDR', 'payable_date' => $this->dateAt(-15), 'status' => Payable::STATUS_OPEN,
            'notes' => 'DEMO-PAYABLE-SUP-001',
        ]);
        $this->firstDemo(Payable::class, ['purchase_order_line_id' => $poLineSubkon->id], [
            ...$base, 'project_id' => $project->id, 'purchase_order_id' => $poLineSubkon->purchase_order_id,
            'goods_receipt_line_id' => null, 'supplier_id' => null,
            'subcontractor_id' => $master['subcontractors'][0]->id,
            'rab_item_id' => $itemA->id, 'quantity' => '5.0000', 'unit_price' => '30000000.00',
            'currency_code' => 'IDR', 'payable_date' => $this->dateAt(-12), 'status' => Payable::STATUS_OPEN,
            'notes' => 'DEMO-PAYABLE-SUB-001',
        ]);

        return $supplier;
    }

    /**
     * Invoice flagship WAJIB via service: createDraft ->
     * submitForApproval (maker site) -> ApprovalService::approve
     * (checker direksi) -> attachBerkas -> receiveInvoicePayment.
     * Guard: skip bila sudah ada invoice Approved/Paid untuk
     * opname_period_id itu; pembayaran di-skip bila sudah Paid.
     *
     * @param  array<string, array{project: Project, contract: Contract}>  $projects
     * @param  array<string, list<OpnamePeriod>>  $opnames
     * @param  array<string, User>  $users
     */
    private function seedInvoicesViaService(Company $company, Branch $branch, array $projects, array $opnames, array $users): void
    {
        $this->invoiceViaService($opnames['DEMO-001'][0], $this->dateAt(-22), $this->dateAt(-19), $users['site'], $users['direksi']);
        $this->invoiceViaService($opnames['DEMO-001'][1], $this->dateAt(-3), null, $users['site'], $users['direksi']);
        $this->invoiceViaService($opnames['DEMO-002'][0], $this->dateAt(-36), null, $users['site'], $users['direksi']);
        $this->seedDemo003DraftInvoice($company, $branch, $projects['DEMO-003'], $opnames['DEMO-003'][0]);
    }

    private function invoiceViaService(OpnamePeriod $opname, string $invoiceDate, ?string $paymentDate, User $maker, User $checker): Invoice
    {
        $existing = Invoice::query()->withoutGlobalScope(BranchScope::class)
            ->where('opname_period_id', $opname->id)
            ->whereIn('status', [Invoice::STATUS_APPROVED, Invoice::STATUS_PAID])
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $service = app(InvoiceService::class);
        $invoice = $service->createDraft(['opname_period_id' => $opname->id, 'invoice_date' => $invoiceDate], $maker);
        $request = $service->submitForApproval((int) $invoice->id, $maker);
        app(ApprovalService::class)->approve($request->id, (int) $checker->id);
        $invoice = $invoice->fresh() ?? $invoice;

        if ($paymentDate !== null && $invoice->status !== Invoice::STATUS_PAID) {
            $this->attachInvoiceBerkas($invoice, 'signed_minutes', $maker);
            $this->attachInvoiceBerkas($invoice, 'invoice_document', $maker);
            app(FinancialTransactionService::class)->receiveInvoicePayment([
                'invoice_id' => $invoice->id, 'transaction_date' => $paymentDate, 'amount' => $invoice->net_amount,
                'reference' => 'DEMO-001-TERMIN-001',
            ], $maker);
        }

        return $invoice->fresh() ?? $invoice;
    }

    private function attachInvoiceBerkas(Invoice $invoice, string $type, User $actor): void
    {
        $usable = DocumentAttachment::query()
            ->where('attachable_type', Invoice::class)->where('attachable_id', $invoice->id)
            ->where('type', $type)->whereIn('status', DocumentAttachment::GATE_STATUSES)->exists();
        if ($usable) {
            return;
        }
        app(InvoiceService::class)->attachBerkas(
            (int) $invoice->id,
            $type,
            UploadedFile::fake()->create($type.'.pdf', 120, 'application/pdf'),
            $actor,
            'Owner Representative',
        );
    }

    /**
     * @param  array{project: Project, contract: Contract}  $data
     */
    private function seedDemo003DraftInvoice(Company $company, Branch $branch, array $data, OpnamePeriod $opname): void
    {
        $this->firstDemo(Invoice::class, ['opname_period_id' => $opname->id], [
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $data['project']->id, 'contract_id' => $data['contract']->id,
            'number' => null, 'status' => Invoice::STATUS_DRAFT, 'invoice_date' => $this->dateAt(-2),
            'currency_code' => 'IDR', 'retention_percent_snapshot' => '5.00',
            'contract_current_value_snapshot' => $data['contract']->currentValue(),
            'gross_amount' => '0.00', 'retention_amount' => '0.00', 'net_amount' => '0.00',
            'notes' => 'DEMO-003-DRAFT-INVOICE',
        ]);
    }

    /**
     * Kas manual factory DEMO-001 (direct_cost ber-rab_item +
     * overhead level proyek), di-guard reference DEMO-*.
     *
     * @param  array<string, array{project: Project, items: list<RabItem>}>  $projects
     * @param  array<string, User>  $users
     */
    private function seedManualCash(array $projects, array $users): void
    {
        $project = $projects['DEMO-001']['project'];
        $this->manualTransaction($project, FinancialTransaction::CATEGORY_DIRECT_COST, '25000000.00', $projects['DEMO-001']['items'][0]->id, 'DEMO-001-DIRECT-001', -12, $users['keuangan']);
        $this->manualTransaction($project, FinancialTransaction::CATEGORY_OVERHEAD, '10000000.00', null, 'DEMO-001-OVERHEAD-001', -8, $users['keuangan']);
    }

    private function manualTransaction(Project $project, string $category, string $amount, ?int $rabItemId, string $reference, int $offset, User $actor): void
    {
        $this->firstDemo(FinancialTransaction::class, ['reference' => $reference, 'project_id' => $project->id], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => $category,
            'transaction_date' => $this->dateAt($offset), 'amount' => $amount, 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => $amount,
            'rab_item_id' => $rabItemId, 'reference' => $reference, 'recorded_by' => $actor->id,
        ]);
    }

    /**
     * Display rows modul sisa (masing-masing >=1 baris).
     *
     * @param  array<string, array{project: Project, contract: Contract, items: list<RabItem>}>  $projects
     * @param  array<string, mixed>  $master
     * @param  array<string, User>  $users
     * @param  array<string, Model>  $procurement
     */
    private function seedDisplayRows(Company $company, Branch $branch, array $projects, array $master, array $users, array $procurement): void
    {
        $this->seedGuaranteesAndTender($company, $branch, $projects, $master);
        $this->seedQualityHse($company, $branch, $projects, $users);
        $this->seedDocuments($company, $branch, $projects, $users, $procurement);
        $this->firstDemo(NotificationLog::class, [
            'company_id' => $company->id, 'recipient' => 'direksi@manpro.local',
            'type' => NotificationLog::TYPE_APPROVAL_SLA_BREACHED,
            'subject_type' => Project::class, 'subject_id' => $projects['DEMO-002']['project']->id,
        ], [
            'branch_id' => $branch->id, 'channel' => NotificationLog::CHANNEL_EMAIL,
            'payload' => ['demo' => true, 'project_code' => 'DEMO-002'],
            'status' => NotificationLog::STATUS_SENT, 'actor_id' => $users['pm']->id,
            'sent_at' => Carbon::now()->addDays(-1)->toDateTimeString(),
        ]);
        $delegation = $this->findDemo(ApprovalDelegation::class, [
            'company_id' => $company->id, 'delegator_id' => $users['direksi']->id, 'delegate_id' => $users['pm']->id,
        ]);
        if ($delegation === null) {
            ApprovalDelegation::create([
                'company_id' => $company->id, 'delegator_id' => $users['direksi']->id, 'delegate_id' => $users['pm']->id,
                'valid_from' => Carbon::now()->addDays(-7)->startOfDay(),
                'valid_to' => Carbon::now()->addDays(30)->endOfDay(), 'is_active' => true,
            ]);
        }
    }

    /**
     * @param  array<string, array{project: Project, contract: Contract}>  $projects
     * @param  array<string, mixed>  $master
     */
    private function seedGuaranteesAndTender(Company $company, Branch $branch, array $projects, array $master): void
    {
        $this->firstDemo(ContractGuarantee::class, [
            'contract_id' => $projects['DEMO-001']['contract']->id, 'type' => ContractGuarantee::TYPE_PERFORMANCE,
        ], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'amount' => '625000000.00',
            'currency_code' => 'IDR', 'issuer' => 'Bank Demo', 'issued_date' => $this->dateAt(-60), 'expires_on' => $this->dateAt(365),
        ]);
        $this->firstDemo(ContractGuarantee::class, [
            'contract_id' => $projects['DEMO-002']['contract']->id, 'type' => ContractGuarantee::TYPE_PERFORMANCE,
        ], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'amount' => '400000000.00',
            'currency_code' => 'IDR', 'issuer' => 'Bank Demo', 'issued_date' => $this->dateAt(-90), 'expires_on' => $this->dateAt(20),
        ]);
        $tender = $this->firstDemo(Tender::class, ['company_id' => $company->id, 'code' => 'DEMO-TND-001'], [
            'branch_id' => $branch->id, 'title' => 'Tender Demo Paket Infrastruktur',
            'client_id' => $master['clients'][0]->id, 'estimated_value' => '9000000000.00',
            'currency_code' => 'IDR', 'submission_deadline' => $this->dateAt(30), 'status' => Tender::STATUS_OPEN,
        ]);
        $participants = [];
        foreach ([['PT Peserta Demo Satu', 'peserta1@demo.local'], ['PT Peserta Demo Dua', 'peserta2@demo.local']] as [$name, $email]) {
            $participants[] = $this->firstDemo(TenderParticipant::class, [
                'tender_id' => $tender->id, 'contact_email' => $email,
            ], [
                'company_id' => $company->id, 'branch_id' => $branch->id, 'participant_name' => $name,
                'contact_name' => 'Kontak '.$name, 'contact_phone' => '081100000009',
            ]);
        }
        foreach ($participants as $index => $participant) {
            $this->firstDemo(TenderBid::class, ['tender_id' => $tender->id, 'participant_id' => $participant->id], [
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'amount' => $index === 0 ? '8700000000.00' : '8900000000.00', 'currency_code' => 'IDR',
                'submitted_at' => $this->dateAt(-2 + $index), 'is_winner' => false,
            ]);
        }
        $this->firstDemo(TenderClarification::class, [
            'tender_id' => $tender->id, 'question' => 'Apakah addendum volume tersedia?',
        ], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'status' => TenderClarification::STATUS_OPEN,
        ]);
    }

    /**
     * @param  array<string, array{project: Project}>  $projects
     * @param  array<string, User>  $users
     */
    private function seedQualityHse(Company $company, Branch $branch, array $projects, array $users): void
    {
        $p1 = $projects['DEMO-001']['project'];
        $p1Items = $projects['DEMO-001']['items'];
        $p2 = $projects['DEMO-002']['project'];
        $p2Items = $projects['DEMO-002']['items'];
        $base = ['company_id' => $company->id, 'branch_id' => $branch->id];
        $this->firstDemo(QualityPlan::class, ['project_id' => $p1->id, 'title' => 'Rencana Mutu Demo DEMO-001'], [
            ...$base, 'rab_item_id' => $p1Items[0]->id, 'notes' => 'DEMO-QP-001',
        ]);
        $this->firstDemo(QualityInspection::class, ['notes' => 'DEMO-QI-001'], [
            ...$base, 'project_id' => $p1->id, 'rab_item_id' => $p1Items[0]->id,
            'inspection_type' => QualityInspection::TYPE_RFI, 'inspection_date' => $this->dateAt(-10),
            'status' => QualityInspection::STATUS_RECORDED, 'result' => QualityInspection::RESULT_ACCEPTED,
            'requested_by' => $users['site']->id, 'inspected_by' => $users['qc']->id,
            'inspected_at' => Carbon::now()->addDays(-10)->toDateTimeString(),
        ]);
        $this->firstDemo(QualityInspection::class, ['notes' => 'DEMO-QI-002'], [
            ...$base, 'project_id' => $p2->id, 'rab_item_id' => $p2Items[0]->id,
            'inspection_type' => QualityInspection::TYPE_CHECKLIST, 'inspection_date' => $this->dateAt(-3),
            'status' => QualityInspection::STATUS_DRAFT, 'requested_by' => $users['site']->id,
        ]);
        $this->firstDemo(LabTest::class, ['notes' => 'DEMO-LAB-001'], [
            ...$base, 'project_id' => $p1->id, 'rab_item_id' => $p1Items[0]->id,
            'test_type' => LabTest::TYPE_CONCRETE, 'sample_date' => $this->dateAt(-12),
            'test_date' => $this->dateAt(-10), 'status' => LabTest::STATUS_RECORDED,
            'result_status' => LabTest::RESULT_PASS, 'result_value' => '25.00', 'result_unit' => 'MPa',
            'tested_by' => $users['qc']->id, 'tested_at' => Carbon::now()->addDays(-10)->toDateTimeString(),
            'external_certificate_number' => 'LAB-DEMO-001',
        ]);
        $this->firstDemo(NonConformance::class, ['number' => 'DEMO-NCR-001'], [
            ...$base, 'project_id' => $p2->id, 'rab_item_id' => $p2Items[0]->id,
            'reported_date' => $this->dateAt(-5), 'description' => 'NCR demo terbuka DEMO-002',
            'status' => NonConformance::STATUS_OPEN, 'opened_by' => $users['qc']->id,
        ]);
        $this->firstDemo(NonConformance::class, ['number' => 'DEMO-NCR-002'], [
            ...$base, 'project_id' => $p1->id, 'rab_item_id' => $p1Items[0]->id,
            'reported_date' => $this->dateAt(-9), 'description' => 'NCR demo tertutup DEMO-001',
            'corrective_action' => 'Perbaikan demo selesai', 'status' => NonConformance::STATUS_CLOSED,
            'opened_by' => $users['qc']->id, 'closed_by' => $users['qc']->id,
            'closed_at' => Carbon::now()->addDays(-2)->toDateTimeString(), 'closed_date' => $this->dateAt(-2),
            'closure_notes' => 'Ditutup demo',
        ]);
        $this->firstDemo(SafetyInspection::class, ['project_id' => $p1->id, 'findings' => 'Temuan safety demo DEMO-001'], [
            ...$base, 'inspection_date' => $this->dateAt(-4), 'inspected_by' => $users['hse']->id,
            'location' => 'Area Demo 001',
        ]);
        $this->firstDemo(Incident::class, ['project_id' => $p2->id, 'description' => 'Insiden demo DEMO-002'], [
            ...$base, 'incident_date' => $this->dateAt(-6), 'reported_by' => $users['hse']->id,
            'incident_type' => 'Near Miss', 'severity' => 'Ringan',
        ]);
        $this->firstDemo(ToolboxMeeting::class, ['project_id' => $p1->id, 'topic' => 'Keselamatan area kerja demo'], [
            ...$base, 'meeting_date' => $this->dateAt(-2), 'led_by' => $users['hse']->id,
            'ppe_check_notes' => 'APD lengkap demo', 'attendees_notes' => 'Hadir demo',
        ]);
    }

    /**
     * @param  array<string, array{project: Project, items: list<RabItem>}>  $projects
     * @param  array<string, User>  $users
     * @param  array<string, Model>  $procurement
     */
    private function seedDocuments(Company $company, Branch $branch, array $projects, array $users, array $procurement): void
    {
        $project = $projects['DEMO-001']['project'];
        $specAttachment = $this->seedAttachment($company, $branch, $project, Project::class, (int) $project->id, 'technical_specification', 'approved', $users);
        $this->seedAttachment($company, $branch, $project, Project::class, (int) $project->id, 'photo_before', 'draft', $users);
        $itemA = $projects['DEMO-001']['items'][0];
        $this->seedAttachment($company, $branch, $project, RabItem::class, (int) $itemA->id, 'shop_drawing', 'draft', $users);
        $materialApproval = $procurement['materialApproval'];
        $this->seedAttachment($company, $branch, $project, MaterialApproval::class, (int) $materialApproval->id, 'material_certificate', 'submitted', $users);
        $transmittal = $this->firstDemo(DocumentTransmittal::class, ['number' => 'DEMO-TRANS-001'], [
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'sender_name' => 'PT Demo ManPro', 'recipient_name' => 'PT Klien Demo Satu',
            'status' => DocumentTransmittal::STATUS_SENT,
            'sent_at' => Carbon::now()->addDays(-3)->toDateTimeString(), 'notes' => 'DEMO-TRANS-001',
        ]);
        $this->firstDemo(DocumentTransmittalLine::class, [
            'document_transmittal_id' => $transmittal->id, 'document_attachment_id' => $specAttachment->id,
        ], ['company_id' => $company->id, 'branch_id' => $branch->id, 'notes' => 'Dokumen demo']);
        $this->firstDemo(ProjectCorrespondence::class, ['company_id' => $company->id, 'project_id' => $project->id, 'direction' => ProjectCorrespondence::DIRECTION_INCOMING, 'number' => 'DEMO-SURAT-001'], [
            'branch_id' => $branch->id, 'letter_date' => $this->dateAt(-15), 'sender_name' => 'PT Klien Demo Satu',
            'subject' => 'Persetujuan jadwal demo', 'status' => ProjectCorrespondence::STATUS_REGISTERED,
        ]);
    }

    /**
     * @param  string  $state  approved|draft|submitted
     */
    private function seedAttachment(Company $company, Branch $branch, Project $project, string $attachableType, int $attachableId, string $type, string $state, array $users): DocumentAttachment
    {
        $lookup = [
            'attachable_type' => $attachableType, 'attachable_id' => $attachableId, 'type' => $type, 'revision_number' => 1,
        ];
        $existing = $this->findDemo(DocumentAttachment::class, $lookup);
        if ($existing !== null) {
            /** @var DocumentAttachment $existing */
            return $existing;
        }
        $factory = DocumentAttachment::factory();
        $factory = match ($state) {
            'approved' => $factory->approved(),
            'submitted' => $factory->submitted(),
            default => $factory->draft(),
        };
        $attachment = $factory->create([
            ...$lookup, 'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
            'title' => 'Dokumen demo '.$type, 'file_path' => 'documents/demo/'.$type.'.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'file_size' => 1024,
            'issuer' => 'PT Klien Demo Satu', 'uploaded_by' => $users['engineering']->id,
            'approved_by' => $state === 'approved' ? $users['direksi']->id : null,
        ]);
        /** @var DocumentAttachment $attachment */

        return $attachment;
    }

    /**
     * DEMO-004 Closed (factory-based): invoice Paid pabrikan
     * beserta kas termin + pelepasan retensi PHO/FHO persis
     * sebesar retensi tertahan sehingga outstanding 0, dan
     * handover PHO/FHO (pola Fase 5 TahapDelapan).
     *
     * @param  array<string, array{project: Project, contract: Contract}>  $projects
     * @param  array<string, list<OpnamePeriod>>  $opnames
     * @param  array<string, User>  $users
     */
    private function seedClosedProject(array $projects, array $opnames, array $users): void
    {
        $data = $projects['DEMO-004'];
        $project = $data['project'];
        $contract = $data['contract'];
        $invoice = $this->firstDemo(Invoice::class, ['number' => 'DEMO-INV-004-001'], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id,
            'project_id' => $project->id, 'contract_id' => $contract->id,
            'opname_period_id' => $opnames['DEMO-004'][0]->id, 'status' => Invoice::STATUS_PAID,
            'invoice_date' => $this->dateAt(-55), 'currency_code' => 'IDR',
            'retention_percent_snapshot' => '5.00', 'contract_current_value_snapshot' => '5000000000.00',
            'gross_amount' => '5000000000.00', 'retention_amount' => '250000000.00', 'net_amount' => '4750000000.00',
            'submitted_by' => $users['site']->id, 'submitted_at' => Carbon::now()->addDays(-55)->toDateTimeString(),
            'approved_by' => $users['direksi']->id, 'approved_at' => Carbon::now()->addDays(-54)->toDateTimeString(),
            'notes' => 'DEMO-INV-004-001',
        ]);
        $this->firstDemo(FinancialTransaction::class, ['reference' => 'DEMO-004-TERMIN-001'], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_IN, 'category' => FinancialTransaction::CATEGORY_TERMIN_RECEIPT,
            'transaction_date' => $this->dateAt(-52), 'amount' => '4750000000.00', 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => '4750000000.00',
            'allocation_amount' => '4750000000.00', 'allocation_currency_code' => 'IDR',
            'invoice_id' => $invoice->id, 'reference' => 'DEMO-004-TERMIN-001', 'recorded_by' => $users['keuangan']->id,
        ]);
        $this->retentionRelease($project, $contract, 'PHO', '100000000.00', 'DEMO-004-RET-PHO-001', -59, $users);
        $this->retentionRelease($project, $contract, 'FHO', '150000000.00', 'DEMO-004-RET-FHO-001', -58, $users);
        foreach ([ProjectHandover::TYPE_PHO => -59, ProjectHandover::TYPE_FHO => -58] as $type => $offset) {
            $this->firstDemo(ProjectHandover::class, ['project_id' => $project->id, 'type' => $type], [
                'company_id' => $project->company_id, 'branch_id' => $project->branch_id,
                'handover_date' => $this->dateAt($offset), 'notes' => 'Serah terima demo '.$type.' DEMO-004',
                'recorded_by' => $users['pm']->id,
            ]);
        }
    }

    private function retentionRelease(Project $project, Contract $contract, string $stage, string $amount, string $reference, int $offset, array $users): void
    {
        $this->firstDemo(FinancialTransaction::class, ['reference' => $reference], [
            'company_id' => $project->company_id, 'branch_id' => $project->branch_id, 'project_id' => $project->id,
            'direction' => FinancialTransaction::DIRECTION_OUT, 'category' => FinancialTransaction::CATEGORY_RETENTION_RELEASE,
            'transaction_date' => $this->dateAt($offset), 'amount' => $amount, 'currency_code' => 'IDR',
            'exchange_rate_to_project' => '1.000000', 'amount_project_currency' => $amount,
            'contract_id' => $contract->id, 'retention_stage' => $stage, 'reference' => $reference,
            'recorded_by' => $users['keuangan']->id,
        ]);
    }

    private function ensurePendingApproval(string $subjectType, int $subjectId, string $subjectKey, User $actor): void
    {
        $pending = ApprovalRequest::query()
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->where('status', ApprovalRequest::STATUS_PENDING)->exists();
        if (! $pending) {
            app(ApprovalService::class)->submit($subjectType, $subjectId, $subjectKey, (int) $actor->id);
        }
    }

    private function dateAt(int $offsetDays): string
    {
        return Carbon::now()->addDays($offsetDays)->toDateString();
    }

    /**
     * Cari baris demo per natural-key (termasuk trashed, lalu
     * restore) tanpa tersaring BranchScope.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $lookup
     */
    private function findDemo(string $modelClass, array $lookup): ?Model
    {
        $query = $modelClass::query()->withoutGlobalScope(BranchScope::class);
        if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $query->withTrashed();
        }
        foreach ($lookup as $key => $value) {
            if ($value === null) {
                $query->whereNull($key);
            } else {
                $query->where($key, $value);
            }
        }
        /** @var Model|null $model */
        $model = $query->first();
        if ($model !== null && method_exists($model, 'trashed') && $model->trashed()) {
            $model->restore();
        }

        return $model;
    }

    /**
     * firstOrCreate demo: baris existing dikembalikan apa adanya
     * (setelah restore bila trashed); baris baru dibuat lewat
     * factory model (atau forceFill untuk model tanpa factory)
     * dengan lookup+attributes tergabung.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $modelClass
     * @param  array<string, mixed>  $lookup
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    private function firstDemo(string $modelClass, array $lookup, array $attributes = []): Model
    {
        $existing = $this->findDemo($modelClass, $lookup);
        if ($existing !== null) {
            /** @var T $existing */
            return $existing;
        }
        $values = [...$attributes, ...$lookup];
        if (method_exists($modelClass, 'factory')) {
            /** @var T $created */
            $created = $modelClass::factory()->create($values);

            return $created;
        }
        $model = new $modelClass;
        $model->forceFill($values);
        $model->save();
        /** @var T $model */

        return $model;
    }
}

<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_draft_material_po_without_number_and_with_derived_total(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $po = app(PurchaseOrderService::class)->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [
                ['material_id' => $kritikal->id, 'quantity' => '60.0000', 'unit_price' => '150000.00'],
                ['material_id' => $biasa->id, 'quantity' => '5.0000', 'unit_price' => '25000.00'],
            ],
        ], $actor);

        $this->assertNull($po->number);
        $this->assertSame('Draft', $po->status);
        $this->assertSame('material', $po->type);
        $this->assertSame('IDR', $po->currency_code);
        $this->assertNull($po->exchange_rate_to_project);
        // 60 x 150000.00 + 5 x 25000.00, bcmath 2dp pola RabRevision::totalAmount().
        $this->assertSame('9125000.00', $po->totalAmount());

        // Snapshot satuan dari material per baris.
        $this->assertSame($unit->id, $po->lines->firstWhere('material_id', $kritikal->id)->unit_id);

        // Satu pembuatan = satu baris audit header (baris lines ditekan).
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', PurchaseOrder::class)
            ->where('auditable_id', $po->id)
            ->where('event', 'created')
            ->count());
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', PurchaseOrderLine::class)
            ->count());
    }

    public function test_over_order_against_request_line_and_mismatches_are_rejected(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $poService = app(PurchaseOrderService::class);
        $requestLine = $this->submittedRequestLine($project, $kritikal, $actor, '100.0000');

        $payload = static fn (string $quantity, int $materialId): array => [
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $materialId,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => $quantity, 'unit_price' => '1000.00',
            ]],
        ];

        // PO pertama merujuk baris MRQ qty 60 dari 100 lolos.
        $poService->createDraft($payload('60.0000', $kritikal->id), $actor);
        $countAfterFirst = PurchaseOrder::query()->count();

        // PO kedua qty 50 -> kumulatif 110 > 100 ditolak sebelum tulis.
        try {
            $poService->createDraft($payload('50.0000', $kritikal->id), $actor);
            $this->fail('Over-order harus PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY', $e->getMessage());
        }

        // Dua baris dalam payload yang sama (40 + 40) juga dijumlah terhadap sisa 40.
        try {
            $poService->createDraft([
                'project_id' => $project->id, 'supplier_id' => $supplier->id,
                'order_date' => '2026-03-06',
                'lines' => [
                    ['material_id' => $kritikal->id, 'purchase_request_line_id' => $requestLine->id, 'quantity' => '30.0000', 'unit_price' => '1000.00'],
                    ['material_id' => $kritikal->id, 'purchase_request_line_id' => $requestLine->id, 'quantity' => '30.0000', 'unit_price' => '1000.00'],
                ],
            ], $actor);
            $this->fail('Dua baris payload yang sama-sama over-order harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY', $e->getMessage());
        }

        // Material lain pada baris rujukan MRQ -> mismatch material.
        try {
            $poService->createDraft($payload('1.0000', $biasa->id), $actor);
            $this->fail('Material berbeda dari baris MRQ harus PURCHASE_ORDER_LINE_MATERIAL_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_MATERIAL_MISMATCH', $e->getMessage());
        }

        // order_date tidak ketat Y-m-d -> ValidationException field order_date.
        try {
            $badDate = $payload('1.0000', $kritikal->id);
            $badDate['order_date'] = '2026-02-30';
            $badDate['lines'][0]['quantity'] = '1.0000';
            // Kecualikan dari guard dengan melepas rujukan MRQ agar validasi tanggal yang berbicara.
            $badDate['lines'][0]['purchase_request_line_id'] = null;
            $poService->createDraft($badDate, $actor);
            $this->fail("order_date '2026-02-30' harus ValidationException field order_date.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order_date', $e->errors());
        }

        // Semua penolakan tidak menulis PO baru.
        $this->assertSame($countAfterFirst, PurchaseOrder::query()->count());
    }

    public function test_update_draft_lines_excludes_own_lines_from_over_order_guard(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);
        $requestLine = $this->submittedRequestLine($project, $kritikal, $actor, '100.0000');

        $po = $service->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $kritikal->id,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => '60.0000', 'unit_price' => '1000.00',
            ]],
        ], $actor);

        // Update PO yang sama ke tepat 100 lolos: baris lamanya sendiri dikecualikan.
        $service->updateDraftLines($po->id, [
            'supplier_id' => $supplier->id,
            'order_date' => '2026-03-07',
            'lines' => [[
                'material_id' => $kritikal->id,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => '100.0000', 'unit_price' => '1000.00',
            ]],
        ], $actor);
        $this->assertSame('100.0000', (string) $po->fresh()->lines->sole()->quantity);
        $this->assertSame('100000.00', $po->fresh()->totalAmount());

        // Satu audit `updated` header dari observer generik; baris
        // yang diganti tidak menulis audit tersendiri.
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', PurchaseOrder::class)
            ->where('auditable_id', $po->id)
            ->where('event', 'updated')
            ->count());
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', PurchaseOrderLine::class)
            ->count());

        // Update ke 101 tetap over-order dan baris tersimpan tidak berubah.
        try {
            $service->updateDraftLines($po->id, [
                'supplier_id' => $supplier->id,
                'order_date' => '2026-03-07',
                'lines' => [[
                    'material_id' => $kritikal->id,
                    'purchase_request_line_id' => $requestLine->id,
                    'quantity' => '101.0000', 'unit_price' => '1000.00',
                ]],
            ], $actor);
            $this->fail('Update over-order harus PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY', $e->getMessage());
        }
        $this->assertSame('100.0000', (string) $po->fresh()->lines->sole()->quantity);
    }

    public function test_rab_mismatch_against_request_line_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $rabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id, 'unit_id' => $unit->id,
        ]);
        $otherRabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id, 'unit_id' => $unit->id,
        ]);
        $this->useCompanyContext($actor);

        $prService = app(PurchaseRequestService::class);
        $pr = $prService->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $kritikal->id, 'rab_item_id' => $rabItem->id, 'quantity' => '100.0000']],
        ], $actor);
        $prService->submit($pr->id, $actor);
        $requestLine = $pr->fresh()->lines->sole();

        // Baris PO menyebut RabItem lain (keduanya terisi, berbeda) -> mismatch.
        try {
            app(PurchaseOrderService::class)->createDraft([
                'project_id' => $project->id, 'supplier_id' => $supplier->id,
                'order_date' => '2026-03-06',
                'lines' => [[
                    'material_id' => $kritikal->id,
                    'rab_item_id' => $otherRabItem->id,
                    'purchase_request_line_id' => $requestLine->id,
                    'quantity' => '10.0000', 'unit_price' => '1000.00',
                ]],
            ], $actor);
            $this->fail('RabItem PO berbeda dari baris MRQ harus PURCHASE_ORDER_LINE_RAB_MISMATCH.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_RAB_MISMATCH', $e->getMessage());
        }

        // Baris PO tanpa rab_item_id merujuk baris MRQ ber-rab tetap lolos di Draft
        // (mismatch hanya bila keduanya terisi dan berbeda — gate Task 4).
        $po = app(PurchaseOrderService::class)->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $kritikal->id,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => '10.0000', 'unit_price' => '1000.00',
            ]],
        ], $actor);
        $this->assertSame('Draft', $po->status);
    }

    public function test_supplier_archived_inactive_or_cross_scope_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $archived = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $archived->delete();
        $inactive = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => false]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreign = Supplier::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => null]);
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchSupplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        foreach ([$archived, $inactive, $foreign, $otherBranchSupplier] as $badSupplier) {
            try {
                $service->createDraft([
                    'project_id' => $project->id, 'supplier_id' => $badSupplier->id,
                    'order_date' => '2026-03-06',
                    'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
                ], $actor);
                $this->fail('Supplier terarsip/nonaktif/luar scope harus SUPPLIER_NOT_USABLE.');
            } catch (DomainException $e) {
                $this->assertSame('SUPPLIER_NOT_USABLE', $e->getMessage());
            }
        }
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_contract_of_other_project_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002']);
        $foreignContract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
        ]);
        $archivedContract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $archivedContract->delete();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        foreach ([$foreignContract, $archivedContract] as $badContract) {
            try {
                $service->createDraft([
                    'project_id' => $project->id, 'supplier_id' => $supplier->id,
                    'contract_id' => $badContract->id,
                    'order_date' => '2026-03-06',
                    'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
                ], $actor);
                $this->fail('Kontrak proyek lain/terarsip harus CONTRACT_OUT_OF_SCOPE.');
            } catch (DomainException $e) {
                $this->assertSame('CONTRACT_OUT_OF_SCOPE', $e->getMessage());
            }
        }
        $this->assertSame(0, PurchaseOrder::query()->count());

        // Kontrak milik proyek yang sama diterima dan tercatat.
        // (Proyek ketiga: contracts.project_id unik, sehingga
        // kontrak proyek pertama yang terarsip di atas tetap
        // menduduki kunci proyeknya.)
        $thirdProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ003']);
        $contract = Contract::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $thirdProject->id,
        ]);
        $po = $service->createDraft([
            'project_id' => $thirdProject->id, 'supplier_id' => $supplier->id,
            'contract_id' => $contract->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
        ], $actor);
        $this->assertSame($contract->id, $po->contract_id);
    }

    public function test_update_draft_lines_only_in_draft_and_closed_project_rejects(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $issued = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'status' => PurchaseOrder::STATUS_ISSUED,
        ]);

        try {
            $service->updateDraftLines($issued->id, [
                'supplier_id' => $supplier->id,
                'order_date' => '2026-03-06',
                'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
            ], $actor);
            $this->fail('updateDraftLines pada Issued harus PURCHASE_ORDER_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_NOT_DRAFT', $e->getMessage());
        }

        // Proyek Closed menolak pembuatan Draft baru dan update Draft.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $closedSupplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $closedMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false,
        ]);

        try {
            $service->createDraft([
                'project_id' => $closedProject->id, 'supplier_id' => $closedSupplier->id,
                'order_date' => '2026-03-06',
                'lines' => [['material_id' => $closedMaterial->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
            ], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $draft = $service->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
        ], $actor);
        $project->forceFill(['status' => Project::STATUS_CLOSED])->save();

        try {
            $service->updateDraftLines($draft->id, [
                'supplier_id' => $supplier->id,
                'order_date' => '2026-03-06',
                'lines' => [['material_id' => $kritikal->id, 'quantity' => '2.0000', 'unit_price' => '1000.00']],
            ], $actor);
            $this->fail('Update pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
    }

    public function test_cross_scope_actor_cannot_create_draft(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $branch->id]);
        $service = app(PurchaseOrderService::class);

        foreach ([$otherBranchActor, $foreignActor] as $outsideActor) {
            $this->useCompanyContext($outsideActor);

            try {
                $service->createDraft([
                    'project_id' => $project->id, 'supplier_id' => $supplier->id,
                    'order_date' => '2026-03-06',
                    'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
                ], $outsideActor);
                $this->fail('Aktor di luar scope harus AuthorizationException.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_exponent_and_nonnumeric_numbers_rejected_and_zero_price_allowed(): void
    {
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $archivedMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false,
        ]);
        $archivedMaterial->delete();
        $inactiveMaterial = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id,
            'is_critical' => false, 'is_active' => false,
        ]);
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $base = [
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
        ];

        $cases = [
            // [quantity, unit_price, field yang menolak]
            ['1e3', '1000.00', 'lines.0.quantity'],
            ['abc', '1000.00', 'lines.0.quantity'],
            ['0', '1000.00', 'lines.0.quantity'],
            ['1.0000', '1e3', 'lines.0.unit_price'],
            ['1.0000', 'abc', 'lines.0.unit_price'],
            ['1.0000', '-5.00', 'lines.0.unit_price'],
        ];

        foreach ($cases as [$quantity, $unitPrice, $field]) {
            try {
                $service->createDraft($base + [
                    'lines' => [['material_id' => $kritikal->id, 'quantity' => $quantity, 'unit_price' => $unitPrice]],
                ], $actor);
                $this->fail("quantity={$quantity} unit_price={$unitPrice} harus ValidationException field {$field}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }

        // Material terarsip/nonaktif tidak boleh masuk baris PO Draft baru.
        foreach ([$archivedMaterial, $inactiveMaterial] as $badMaterial) {
            try {
                $service->createDraft($base + [
                    'lines' => [['material_id' => $badMaterial->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
                ], $actor);
                $this->fail('Material terarsip/nonaktif harus MATERIAL_NOT_USABLE.');
            } catch (DomainException $e) {
                $this->assertSame('MATERIAL_NOT_USABLE', $e->getMessage());
            }
        }

        // Mata uang tak dikenal ditolak sebagai ValidationException field currency_code.
        try {
            $service->createDraft($base + [
                'currency_code' => 'ZZZ',
                'lines' => [['material_id' => $kritikal->id, 'quantity' => '1.0000', 'unit_price' => '1000.00']],
            ], $actor);
            $this->fail('currency_code tak dikenal harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('currency_code', $e->errors());
        }

        $this->assertSame(0, PurchaseOrder::query()->count());

        // Harga nol dibolehkan (bukan requirePositiveMoney): total baris nol.
        $po = $service->createDraft($base + [
            'lines' => [['material_id' => $kritikal->id, 'quantity' => '2.0000', 'unit_price' => '0.00']],
        ], $actor);
        $this->assertSame('0.00', $po->totalAmount());
        $this->assertSame('0.00', (string) $po->lines->sole()->unit_price);
    }

    public function test_filament_create_purchase_order_persists_draft_without_number(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-orders.view', 'procurement.purchase-orders.create', 'procurement.purchase-orders.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/purchase-orders/create')->assertOk();

        Livewire::test(CreatePurchaseOrder::class)
            ->fillForm([
                'project_id' => $project->id,
                'supplier_id' => $supplier->id,
                'order_date' => '2026-03-06',
                'lines' => [[
                    'material_id' => $kritikal->id,
                    'quantity' => '60.0000',
                    'unit_price' => '150000.00',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $po = PurchaseOrder::query()->sole();
        $this->assertNull($po->number);
        $this->assertSame('Draft', $po->status);
        $this->assertSame('material', $po->type);
        $this->assertSame('9000000.00', $po->totalAmount());
        $this->assertDatabaseHas('purchase_orders', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'status' => 'Draft',
        ]);

        // Daftar PO (termasuk kolom total turunan) ter-render.
        $this->get('/admin/purchase-orders')->assertOk();
    }

    public function test_filament_edit_draft_replaces_lines_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-orders.view', 'procurement.purchase-orders.create', 'procurement.purchase-orders.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $po = app(PurchaseOrderService::class)->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [['material_id' => $kritikal->id, 'quantity' => '60.0000', 'unit_price' => '150000.00']],
        ], $actor);

        Livewire::test(EditPurchaseOrder::class, ['record' => $po->id])
            ->fillForm([
                'lines' => [[
                    'material_id' => $kritikal->id,
                    'quantity' => '70.0000',
                    'unit_price' => '150000.00',
                ]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $po->fresh();
        $this->assertSame('70.0000', (string) $fresh->lines->sole()->quantity);
        $this->assertSame('10500000.00', $fresh->totalAmount());
        $this->assertSame('Draft', $fresh->status);
        $this->assertNull($fresh->number);
    }

    /**
     * Buat baris MRQ Submitted untuk satu material proyek.
     */
    private function submittedRequestLine(Project $project, Material $material, User $actor, string $quantity): PurchaseRequestLine
    {
        $prService = app(PurchaseRequestService::class);
        $pr = $prService->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => $quantity]],
        ], $actor);
        $prService->submit($pr->id, $actor);

        return $pr->fresh()->lines->sole();
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001 dengan dua material (satu kritis,
     * satu biasa), supplier aktif se-scope, dan aktor se-scope.
     *
     * @return array{Company, Branch, Project, Unit, Material, Material, Supplier, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $kritikal = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $biasa = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $kritikal, $biasa, $supplier, $actor];
    }
}

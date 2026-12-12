<?php

namespace Tests\Feature\Procurement;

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
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseRequest;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseRequest;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PurchaseRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_persists_numbered_request_with_snapshot_unit_and_strict_dates(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);

        $pr = app(PurchaseRequestService::class)->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
        ], $actor);

        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001', $pr->number);
        $this->assertSame('Draft', $pr->status);
        $this->assertSame($unit->id, $pr->lines->first()->unit_id);
        $this->assertSame('2026-03-05', $pr->lines->first()->required_date->format('Y-m-d'));
    }

    public function test_invalid_line_date_quantity_and_archived_material_rejected_without_burning_number(): void
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $archivedMaterial = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
        $archivedMaterial->delete();
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $service = app(PurchaseRequestService::class);

        // required_date tidak ketat Y-m-d: '05/03/2026' dan '2026-02-30'.
        foreach (['05/03/2026', '2026-02-30'] as $invalidDate) {
            try {
                $service->create([
                    'project_id' => $project->id,
                    'lines' => [['material_id' => $material->id, 'quantity' => '10.0000', 'required_date' => $invalidDate]],
                ], $actor);
                $this->fail("required_date {$invalidDate} harus ValidationException field lines.0.required_date.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('lines.0.required_date', $e->errors());
            }
        }

        // quantity nol wajib > 0.
        try {
            $service->create([
                'project_id' => $project->id,
                'lines' => [['material_id' => $material->id, 'quantity' => '0', 'required_date' => '2026-03-05']],
            ], $actor);
            $this->fail('quantity 0 harus ValidationException field lines.0.quantity.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.quantity', $e->errors());
        }

        // Material terarsip tidak usable.
        try {
            $service->create([
                'project_id' => $project->id,
                'lines' => [['material_id' => $archivedMaterial->id, 'quantity' => '10.0000', 'required_date' => '2026-03-05']],
            ], $actor);
            $this->fail('Material terarsip harus DomainException MATERIAL_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('MATERIAL_NOT_USABLE', $e->getMessage());
        }

        // Ketiga penolakan tidak membakar nomor.
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_REQUEST')->count());

        $pr = $service->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
        ], $actor);
        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001', $pr->number);
    }

    public function test_submit_freezes_lines_and_cancel_transitions(): void
    {
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseRequestService::class);

        $pr = $service->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
        ], $actor);
        $number = $pr->number;

        // updateDraft pada Draft mengganti seluruh baris, nomor tetap.
        $service->updateDraft($pr->id, [
            'lines' => [['material_id' => $material->id, 'quantity' => '80.0000', 'required_date' => '2026-03-06']],
        ], $actor);
        $this->assertSame('80.0000', (string) $pr->fresh()->lines->sole()->quantity);
        $this->assertSame($number, $pr->fresh()->number);

        $service->submit($pr->id, $actor);
        $fresh = $pr->fresh();
        $this->assertSame('Submitted', $fresh->status);
        $this->assertNotNull($fresh->submitted_at);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', PurchaseRequest::class)
            ->where('auditable_id', $pr->id)
            ->where('event', 'submitted')
            ->count());

        // Baris beku sesudah Submitted.
        try {
            $service->updateDraft($pr->id, [
                'lines' => [['material_id' => $material->id, 'quantity' => '1.0000']],
            ], $actor);
            $this->fail('updateDraft pada Submitted harus PURCHASE_REQUEST_NOT_DRAFT.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_REQUEST_NOT_DRAFT', $e->getMessage());
        }

        // Submit kedua ditolak.
        try {
            $service->submit($pr->id, $actor);
            $this->fail('Submit kedua harus PURCHASE_REQUEST_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_REQUEST_INVALID_TRANSITION', $e->getMessage());
        }

        // Cancel dari Submitted lolos; tepat satu audit cancelled.
        $service->cancel($pr->id, $actor);
        $this->assertSame('Cancelled', $pr->fresh()->status);
        $this->assertSame(1, AuditLog::query()
            ->where('auditable_type', PurchaseRequest::class)
            ->where('auditable_id', $pr->id)
            ->where('event', 'cancelled')
            ->count());
    }

    public function test_cancel_rejected_when_referenced_by_non_cancelled_purchase_order(): void
    {
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->useCompanyContext($actor);
        $service = app(PurchaseRequestService::class);

        $submittedMrq = function () use ($service, $project, $material, $actor): PurchaseRequest {
            $pr = $service->create([
                'project_id' => $project->id,
                'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
            ], $actor);
            $service->submit($pr->id, $actor);

            return $pr->fresh();
        };

        // MRQ tanpa PO tetap bisa di-cancel dari Submitted.
        $free = $submittedMrq();
        $service->cancel($free->id, $actor);
        $this->assertSame('Cancelled', $free->fresh()->status);

        // MRQ dirujuk baris PO Draft (dibuat lewat service PO) ->
        // cancel ditolak fail-closed, status & audit tak berubah.
        $draftMrq = $submittedMrq();
        $draftPo = app(PurchaseOrderService::class)->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $material->id,
                'purchase_request_line_id' => $draftMrq->lines->sole()->id,
                'quantity' => '10.0000', 'unit_price' => '1000.00',
            ]],
        ], $actor);
        $this->assertSame('Draft', $draftPo->status);

        try {
            $service->cancel($draftMrq->id, $actor);
            $this->fail('Cancel MRQ ber-PO Draft harus PURCHASE_REQUEST_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_REQUEST_INVALID_TRANSITION', $e->getMessage());
        }
        $this->assertSame('Submitted', $draftMrq->fresh()->status);
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', PurchaseRequest::class)
            ->where('auditable_id', $draftMrq->id)
            ->where('event', 'cancelled')
            ->count());

        // MRQ dirujuk baris PO Issued -> cancel juga ditolak.
        $issuedMrq = $submittedMrq();
        $issuedPo = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'status' => PurchaseOrder::STATUS_ISSUED,
        ]);
        PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $issuedPo->id,
            'material_id' => $material->id, 'unit_id' => $unit->id,
            'purchase_request_line_id' => $issuedMrq->lines->sole()->id,
        ]);

        try {
            $service->cancel($issuedMrq->id, $actor);
            $this->fail('Cancel MRQ ber-PO Issued harus PURCHASE_REQUEST_INVALID_TRANSITION.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_REQUEST_INVALID_TRANSITION', $e->getMessage());
        }
        $this->assertSame('Submitted', $issuedMrq->fresh()->status);

        // Satu-satunya rujukan pada PO Cancelled tidak memblokir.
        $cancelledMrq = $submittedMrq();
        $cancelledPo = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'status' => PurchaseOrder::STATUS_CANCELLED,
        ]);
        PurchaseOrderLine::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'purchase_order_id' => $cancelledPo->id,
            'material_id' => $material->id, 'unit_id' => $unit->id,
            'purchase_request_line_id' => $cancelledMrq->lines->sole()->id,
        ]);
        $service->cancel($cancelledMrq->id, $actor);
        $this->assertSame('Cancelled', $cancelledMrq->fresh()->status);
    }

    public function test_cross_project_rab_item_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002']);
        $foreignRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
        ]);
        $foreignRabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $otherProject->id, 'rab_revision_id' => $foreignRevision->id,
        ]);
        $this->useCompanyContext($actor);

        try {
            app(PurchaseRequestService::class)->create([
                'project_id' => $project->id,
                'lines' => [[
                    'material_id' => $material->id,
                    'rab_item_id' => $foreignRabItem->id,
                    'quantity' => '10.0000',
                ]],
            ], $actor);
            $this->fail('RabItem proyek lain harus RAB_ITEM_NOT_USABLE.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_NOT_USABLE', $e->getMessage());
        }
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_REQUEST')->count());
    }

    public function test_closed_project_rejects_create_before_numbering(): void
    {
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $this->useCompanyContext($actor);

        try {
            app(PurchaseRequestService::class)->create([
                'project_id' => $closedProject->id,
                'lines' => [['material_id' => $material->id, 'quantity' => '10.0000']],
            ], $actor);
            $this->fail('Create pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_REQUEST')->count());
    }

    public function test_out_of_scope_actor_cannot_create(): void
    {
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchActor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignActor = User::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => $branch->id]);
        $service = app(PurchaseRequestService::class);

        foreach ([$otherBranchActor, $foreignActor] as $outsideActor) {
            $this->useCompanyContext($outsideActor);

            try {
                $service->create([
                    'project_id' => $project->id,
                    'lines' => [['material_id' => $material->id, 'quantity' => '10.0000']],
                ], $outsideActor);
                $this->fail('Aktor di luar scope harus AuthorizationException.');
            } catch (AuthorizationException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, IssuedDocumentNumber::query()->where('document_type', 'PURCHASE_REQUEST')->count());
    }

    public function test_filament_create_purchase_request_persists_draft_with_number(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-requests.view', 'procurement.purchase-requests.create', 'procurement.purchase-requests.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/purchase-requests/create')->assertOk();

        Livewire::test(CreatePurchaseRequest::class)
            ->fillForm([
                'project_id' => $project->id,
                'lines' => [[
                    'material_id' => $material->id,
                    'quantity' => '100.0000',
                    'required_date' => '2026-03-05',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('purchase_requests', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'project_id' => $project->id,
            'number' => 'KNS-JKT-PRJ001-PURCHASE_REQUEST-2026-000001',
            'status' => 'Draft',
            'requested_by' => $actor->id,
        ]);
        $this->assertDatabaseHas('purchase_request_lines', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'material_id' => $material->id,
            'unit_id' => $unit->id,
        ]);
    }

    public function test_filament_edit_draft_replaces_lines_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $material, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-requests.view', 'procurement.purchase-requests.create', 'procurement.purchase-requests.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $pr = app(PurchaseRequestService::class)->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '100.0000', 'required_date' => '2026-03-05']],
        ], $actor);

        Livewire::test(EditPurchaseRequest::class, ['record' => $pr->id])
            ->fillForm([
                'lines' => [[
                    'material_id' => $material->id,
                    'quantity' => '80.0000',
                    'required_date' => '2026-03-06',
                ]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $pr->fresh();
        $this->assertSame('80.0000', (string) $fresh->lines->sole()->quantity);
        $this->assertSame($pr->number, $fresh->number);
        $this->assertSame('Draft', $fresh->status);
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001 dengan satu material aktif se-scope.
     *
     * @return array{Company, Branch, Project, Unit, Material, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => true]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $actor];
    }
}

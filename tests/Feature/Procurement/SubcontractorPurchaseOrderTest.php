<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Audit\Models\AuditLog;
use App\Domains\Platform\Numbering\Models\IssuedDocumentNumber;
use App\Domains\Procurement\Filament\Resources\Pages\CreatePurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\EditPurchaseOrder;
use App\Domains\Procurement\Filament\Resources\Pages\ListPurchaseOrders;
use App\Domains\Procurement\Models\MaterialApproval;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseOrderLine;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use Database\Seeders\RolesPermissionsSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SubcontractorPurchaseOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_issue_subcontractor_po_against_rab_item(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $this->useCompanyContext($actor);

        $po = app(PurchaseOrderService::class)->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '20.0000', 'unit_price' => '500000.00']],
        ], $actor);

        $this->assertSame('subcontractor', $po->type);
        $this->assertNull($po->number);
        $this->assertSame('Draft', $po->status);
        $this->assertNull($po->supplier_id);
        $this->assertSame($subkon->id, (int) $po->subcontractor_id);
        $this->assertSame('10000000.00', $po->totalAmount());

        // Baris subkon menempel RabItem: tanpa material/MRQ, unit
        // disnapshot dari RabItem.unit_id, progres mulai nol.
        $line = $po->lines->sole();
        $this->assertSame($item->id, (int) $line->rab_item_id);
        $this->assertNull($line->material_id);
        $this->assertNull($line->purchase_request_line_id);
        $this->assertSame($unit->id, (int) $line->unit_id);
        $this->assertSame('0.0000', (string) $line->received_quantity);
        $this->assertSame('0.0000', (string) $line->certified_quantity);

        $issued = app(PurchaseOrderService::class)->issue($po->id, $actor);
        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number);
        // Tidak ada MaterialApproval yang dibuat/dibutuhkan pada jalur subkon:
        $this->assertSame(0, MaterialApproval::query()->count());
        $this->assertSame('10000000.00', $issued->totalAmount());
        $this->assertSame('Issued', $issued->status);
        $this->assertSame('1.000000', (string) $issued->exchange_rate_to_project);
        $this->assertSame($actor->id, (int) $issued->issued_by);
        $this->assertNotNull($issued->issued_at);

        // Satu audit `created` header dan satu audit manual `issued`;
        // tidak ada audit baris tersendiri.
        $this->assertSame(1, $this->purchaseOrderAuditCount($po->id, 'created'));
        $this->assertSame(1, $this->purchaseOrderAuditCount($po->id, 'issued'));
        $this->assertSame(0, $this->purchaseOrderAuditCount($po->id, 'updated'));
        $this->assertSame(0, AuditLog::query()
            ->where('auditable_type', PurchaseOrderLine::class)
            ->count());
    }

    public function test_subcontractor_quantity_cumulative_above_rab_volume_is_rejected(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $payload = static fn (mixed $subcontractorId, mixed $rabItemId, string $quantity): array => [
            'project_id' => $project->id, 'subcontractor_id' => $subcontractorId,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $rabItemId, 'quantity' => $quantity, 'unit_price' => '500000.00']],
        ];

        // PO subkon pertama 80 dari volume 100 lolos (Draft termasuk hitungan).
        $first = $service->createSubcontractorDraft($payload($subkon->id, $item->id, '80.0000'), $actor);
        $this->assertSame(1, PurchaseOrder::query()->count());

        // Baris/PO berikutnya 30 -> kumulatif 110 > volume 100 ditolak.
        try {
            $service->createSubcontractorDraft($payload($subkon->id, $item->id, '30.0000'), $actor);
            $this->fail('Qty subkon kumulatif di atas volume RabItem harus SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME', $e->getMessage());
        }

        // Dua baris payload yang sama-sama merujuk RabItem yang sama
        // (10 + 15) juga dijumlah terhadap sisa volume 20.
        try {
            $service->createSubcontractorDraft([
                'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
                'order_date' => '2026-03-07',
                'lines' => [
                    ['rab_item_id' => $item->id, 'quantity' => '10.0000', 'unit_price' => '500000.00'],
                    ['rab_item_id' => $item->id, 'quantity' => '15.0000', 'unit_price' => '500000.00'],
                ],
            ], $actor);
            $this->fail('Dua baris payload yang sama-sama di atas sisa volume harus ditolak.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME', $e->getMessage());
        }

        // Baris tanpa rab_item_id -> ValidationException lines.0.rab_item_id.
        try {
            $service->createSubcontractorDraft($payload($subkon->id, null, '1.0000'), $actor);
            $this->fail('Baris subkon tanpa rab_item_id harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.rab_item_id', $e->errors());
        }

        // Subkontraktor terarsip -> SUBCONTRACTOR_NOT_USABLE.
        $archivedSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $archivedSubkon->delete();
        $inactiveSubkon = Subcontractor::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'is_active' => false,
        ]);
        $foreignCompany = Company::factory()->create(['code' => 'AFK']);
        $foreignSubkon = Subcontractor::factory()->create(['company_id' => $foreignCompany->id, 'branch_id' => null]);
        $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'SBY']);
        $otherBranchSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $otherBranch->id]);

        foreach ([$archivedSubkon, $inactiveSubkon, $foreignSubkon, $otherBranchSubkon] as $badSubkon) {
            try {
                $service->createSubcontractorDraft($payload($badSubkon->id, $item->id, '1.0000'), $actor);
                $this->fail('Subkontraktor terarsip/nonaktif/luar scope harus SUBCONTRACTOR_NOT_USABLE.');
            } catch (DomainException $e) {
                $this->assertSame('SUBCONTRACTOR_NOT_USABLE', $e->getMessage());
            }
        }

        // RabItem terarsip dan RabItem proyek lain -> RAB_ITEM_NOT_USABLE.
        $archivedRabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $item->rab_revision_id, 'unit_id' => $unit->id,
        ]);
        $archivedRabItem->delete();
        $otherProject = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ002']);
        $otherRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $otherProject->id,
        ]);
        $foreignRabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $otherProject->id, 'rab_revision_id' => $otherRevision->id, 'unit_id' => $unit->id,
        ]);

        foreach ([$archivedRabItem, $foreignRabItem] as $badRabItem) {
            try {
                $service->createSubcontractorDraft($payload($subkon->id, $badRabItem->id, '1.0000'), $actor);
                $this->fail('RabItem terarsip/proyek lain harus RAB_ITEM_NOT_USABLE.');
            } catch (DomainException $e) {
                $this->assertSame('RAB_ITEM_NOT_USABLE', $e->getMessage());
            }
        }

        // Bentuk eksponen/non-numerik ditolak ValidationException per field
        // sebelum bcmath; harga negatif juga ditolak.
        $numberCases = [
            ['1e3', '500000.00', 'lines.0.quantity'],
            ['abc', '500000.00', 'lines.0.quantity'],
            ['1.0000', '1e3', 'lines.0.unit_price'],
            ['1.0000', '-5.00', 'lines.0.unit_price'],
        ];

        foreach ($numberCases as [$quantity, $unitPrice, $field]) {
            try {
                $service->createSubcontractorDraft([
                    'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
                    'order_date' => '2026-03-07',
                    'lines' => [['rab_item_id' => $item->id, 'quantity' => $quantity, 'unit_price' => $unitPrice]],
                ], $actor);
                $this->fail("quantity={$quantity} unit_price={$unitPrice} harus ValidationException field {$field}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }

        // Semua penolakan tidak menulis PO baru.
        $this->assertSame(1, PurchaseOrder::query()->count());

        // PO Draft yang di-cancel dikecualikan dari hitungan kumulatif:
        // sesudah cancel, qty penuh volume dapat dibuat lagi.
        $service->cancel($first->id, $actor);
        $replacement = $service->createSubcontractorDraft($payload($subkon->id, $item->id, '100.0000'), $actor);
        $this->assertSame('Draft', $replacement->status);
    }

    public function test_subcontractor_usability_rechecked_at_issue(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $payload = static fn (int $subcontractorId, int $rabItemId): array => [
            'project_id' => $project->id, 'subcontractor_id' => $subcontractorId,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $rabItemId, 'quantity' => '1.0000', 'unit_price' => '500000.00']],
        ];

        // Subkon diarsipkan sesudah Draft -> issue SUBCONTRACTOR_NOT_USABLE sebelum nomor.
        $draftArchived = $service->createSubcontractorDraft($payload($subkon->id, $item->id), $actor);
        $subkon->delete();

        try {
            $service->issue($draftArchived->id, $actor);
            $this->fail('Subkontraktor terarsip sesudah Draft harus SUBCONTRACTOR_NOT_USABLE saat terbit.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_NOT_USABLE', $e->getMessage());
        }

        // Subkon dinonaktifkan antara Draft dan issue -> kode yang sama.
        $inactiveSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $draftInactive = $service->createSubcontractorDraft($payload($inactiveSubkon->id, $item->id), $actor);
        $inactiveSubkon->forceFill(['is_active' => false])->saveQuietly();

        try {
            $service->issue($draftInactive->id, $actor);
            $this->fail('Subkontraktor nonaktif sesudah Draft harus SUBCONTRACTOR_NOT_USABLE saat terbit.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_NOT_USABLE', $e->getMessage());
        }

        // RabItem diarsipkan antara Draft dan issue -> RAB_ITEM_NOT_USABLE.
        $secondItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $item->rab_revision_id,
            'unit_id' => $unit->id, 'volume' => '100.0000',
        ]);
        $usableSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $draftArchivedRab = $service->createSubcontractorDraft($payload($usableSubkon->id, $secondItem->id), $actor);
        $secondItem->delete();

        try {
            $service->issue($draftArchivedRab->id, $actor);
            $this->fail('RabItem terarsip sesudah Draft harus RAB_ITEM_NOT_USABLE saat terbit.');
        } catch (DomainException $e) {
            $this->assertSame('RAB_ITEM_NOT_USABLE', $e->getMessage());
        }

        // Seluruh penolakan terjadi sebelum alokasi nomor mana pun.
        $this->assertSame(0, $this->purchaseOrderRegistryCount());
        foreach ([$draftArchived, $draftInactive, $draftArchivedRab] as $draft) {
            $this->assertSame('Draft', $draft->fresh()->status);
            $this->assertNull($draft->fresh()->number);
        }
    }

    public function test_material_line_keys_on_subcontractor_line_are_rejected(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $material = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false,
        ]);
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);
        $requestLine = $this->submittedRequestLine($project, $material, $actor);

        $base = [
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-07',
        ];

        // Kunci material_id terisi pada baris subkon -> ValidationException
        // field lines.0.material_id (tidak ada baris hibrida).
        try {
            $service->createSubcontractorDraft($base + [
                'lines' => [[
                    'rab_item_id' => $item->id, 'material_id' => $material->id,
                    'quantity' => '1.0000', 'unit_price' => '500000.00',
                ]],
            ], $actor);
            $this->fail('material_id terisi pada baris subkon harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.material_id', $e->errors());
        }

        // Kunci purchase_request_line_id terisi -> field terkait.
        try {
            $service->createSubcontractorDraft($base + [
                'lines' => [[
                    'rab_item_id' => $item->id, 'purchase_request_line_id' => $requestLine->id,
                    'quantity' => '1.0000', 'unit_price' => '500000.00',
                ]],
            ], $actor);
            $this->fail('purchase_request_line_id terisi pada baris subkon harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.purchase_request_line_id', $e->errors());
        }

        $this->assertSame(0, PurchaseOrder::query()->count());

        // Kunci itu dengan nilai null (bukan terisi) diterima dan tidak
        // pernah mengisi material/MRQ pada baris tersimpan.
        $po = $service->createSubcontractorDraft($base + [
            'lines' => [[
                'rab_item_id' => $item->id, 'material_id' => null, 'purchase_request_line_id' => null,
                'quantity' => '1.0000', 'unit_price' => '500000.00',
            ]],
        ], $actor);
        $this->assertNull($po->lines->sole()->material_id);
        $this->assertNull($po->lines->sole()->purchase_request_line_id);
    }

    public function test_update_subcontractor_draft_lines_excludes_own_lines_from_rab_volume_guard(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $po = $service->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '80.0000', 'unit_price' => '500000.00']],
        ], $actor);

        // Update PO yang sama ke tepat volume lolos: baris lamanya sendiri
        // dikecualikan dari hitungan volume lama.
        $service->updateDraftLines($po->id, [
            'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-08',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '100.0000', 'unit_price' => '500000.00']],
        ], $actor);
        $this->assertSame('100.0000', (string) $po->fresh()->lines->sole()->quantity);
        $this->assertSame('subcontractor', $po->fresh()->type);

        // Update ke 101 tetap di atas volume dan baris tersimpan tidak berubah.
        try {
            $service->updateDraftLines($po->id, [
                'subcontractor_id' => $subkon->id,
                'order_date' => '2026-03-08',
                'lines' => [['rab_item_id' => $item->id, 'quantity' => '101.0000', 'unit_price' => '500000.00']],
            ], $actor);
            $this->fail('Update di atas volume RabItem harus SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME', $e->getMessage());
        }
        $this->assertSame('100.0000', (string) $po->fresh()->lines->sole()->quantity);

        // Payload tidak dapat mengubah type header tersimpan: percobaan
        // mengupdate sebagai material (kunci material terisi) ditolak
        // validasi baris subkon dan header tetap subcontractor.
        $material = Material::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false,
        ]);

        try {
            $service->updateDraftLines($po->id, [
                'type' => 'material',
                'subcontractor_id' => $subkon->id,
                'order_date' => '2026-03-08',
                'lines' => [[
                    'rab_item_id' => $item->id, 'material_id' => $material->id,
                    'quantity' => '1.0000', 'unit_price' => '500000.00',
                ]],
            ], $actor);
            $this->fail('Update PO subkon dengan baris material harus ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.material_id', $e->errors());
        }
        $this->assertSame('subcontractor', $po->fresh()->type);
        $this->assertSame('100.0000', (string) $po->fresh()->lines->sole()->quantity);

        // Mengganti subkontraktor pada update Draft subkon bekerja lewat
        // header tersimpan (subkontraktor baru terisi, supplier tetap null).
        $replacementSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $service->updateDraftLines($po->id, [
            'subcontractor_id' => $replacementSubkon->id,
            'order_date' => '2026-03-08',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '90.0000', 'unit_price' => '500000.00']],
        ], $actor);
        $fresh = $po->fresh();
        $this->assertSame($replacementSubkon->id, (int) $fresh->subcontractor_id);
        $this->assertNull($fresh->supplier_id);
        $this->assertSame('90.0000', (string) $fresh->lines->sole()->quantity);
    }

    public function test_subcontractor_closed_project_and_bad_date_are_rejected(): void
    {
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $payload = static fn (int $projectId, int $subcontractorId, int $rabItemId): array => [
            'project_id' => $projectId, 'subcontractor_id' => $subcontractorId,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $rabItemId, 'quantity' => '1.0000', 'unit_price' => '500000.00']],
        ];

        // order_date tidak ketat Y-m-d -> ValidationException field order_date.
        try {
            $badDate = $payload($project->id, $subkon->id, $item->id);
            $badDate['order_date'] = '2026-02-30';
            $service->createSubcontractorDraft($badDate, $actor);
            $this->fail("order_date '2026-02-30' harus ValidationException field order_date.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order_date', $e->errors());
        }

        // Proyek Closed menolak pembuatan Draft subkon baru.
        $closedProject = Project::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'code' => 'PRJ009', 'status' => Project::STATUS_CLOSED,
        ]);
        $closedRevision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $closedProject->id,
        ]);
        $closedRabItem = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $closedProject->id, 'rab_revision_id' => $closedRevision->id, 'unit_id' => $unit->id,
        ]);
        $closedSubkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        try {
            $service->createSubcontractorDraft($payload($closedProject->id, $closedSubkon->id, $closedRabItem->id), $actor);
            $this->fail('Create subkon pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }
        $this->assertSame(0, PurchaseOrder::query()->count());

        // Draft subkon pada proyek yang kemudian Closed menolak update dan
        // issue dengan PROJECT_CLOSED sebelum nomor (preseden gate pertama
        // pada mutator sesudah scope, sebelum cek domain lain).
        $draft = $service->createSubcontractorDraft($payload($project->id, $subkon->id, $item->id), $actor);
        $project->forceFill(['status' => Project::STATUS_CLOSED])->save();

        try {
            $service->updateDraftLines($draft->id, $payload($project->id, $subkon->id, $item->id), $actor);
            $this->fail('Update subkon pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        try {
            $service->issue($draft->id, $actor);
            $this->fail('Issue subkon pada proyek Closed harus PROJECT_CLOSED sebelum nomor.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        // Preseden ruling Task 4 pada cancel: PROJECT_CLOSED adalah gate
        // pertama pada mutator, sebelum cek status/code domain lain —
        // cancel Draft maupun Completed pada proyek Closed sama-sama
        // PROJECT_CLOSED (bukan PURCHASE_ORDER_NOT_CANCELLABLE).
        try {
            $service->cancel($draft->id, $actor);
            $this->fail('Cancel Draft subkon pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $completed = PurchaseOrder::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'type' => PurchaseOrder::TYPE_SUBCONTRACTOR,
            'supplier_id' => null, 'subcontractor_id' => $subkon->id,
            'status' => PurchaseOrder::STATUS_COMPLETED,
            'number' => 'KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000099',
        ]);

        try {
            $service->cancel($completed->id, $actor);
            $this->fail('Cancel Completed subkon pada proyek Closed harus PROJECT_CLOSED.');
        } catch (DomainException $e) {
            $this->assertSame('PROJECT_CLOSED', $e->getMessage());
        }

        $this->assertNull($draft->fresh()->number);
        $this->assertSame('Draft', $draft->fresh()->status);
        $this->assertSame(0, $this->purchaseOrderRegistryCount());
    }

    public function test_filament_create_subcontractor_purchase_order_persists_and_issue_action_works(): void
    {
        // Pola terpilih (Interfaces Task 5): satu form dua-jenis pada
        // CreatePurchaseOrder/EditPurchaseOrder — pemilih `type`
        // (live, default material) mengaktifkan blok subkontraktor
        // (field subcontractor_id + rab_item_id wajib per baris),
        // bukan halaman create khusus terpisah.
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-orders.view', 'procurement.purchase-orders.create', 'procurement.purchase-orders.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $this->get('/admin/purchase-orders/create')->assertOk();

        Livewire::test(CreatePurchaseOrder::class)
            ->fillForm([
                'type' => 'subcontractor',
                'project_id' => $project->id,
                'subcontractor_id' => $subkon->id,
                'order_date' => '2026-03-07',
                'lines' => [[
                    'rab_item_id' => $item->id,
                    'quantity' => '20.0000',
                    'unit_price' => '500000.00',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $po = PurchaseOrder::query()->sole();
        $this->assertSame('subcontractor', $po->type);
        $this->assertNull($po->number);
        $this->assertSame('Draft', $po->status);
        $this->assertNull($po->supplier_id);
        $this->assertSame($subkon->id, (int) $po->subcontractor_id);
        $this->assertSame('10000000.00', $po->totalAmount());
        $this->assertSame($item->id, (int) $po->lines->sole()->rab_item_id);
        $this->assertNull($po->lines->sole()->material_id);

        // Aksi issue yang sama dengan PO material menerbitkan PO subkon.
        Livewire::test(ListPurchaseOrders::class)
            ->assertTableActionVisible('issue', $po)
            ->callTableAction('issue', $po);

        $issued = $po->fresh();
        $this->assertSame('Issued', $issued->status);
        $this->assertSame('KNS-JKT-PRJ001-PURCHASE_ORDER-2026-000001', $issued->number);
    }

    public function test_filament_edit_subcontractor_draft_replaces_lines_via_service(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->scenario();
        $actor->givePermissionTo(['procurement.purchase-orders.view', 'procurement.purchase-orders.create', 'procurement.purchase-orders.update']);
        $this->useCompanyContext($actor);
        $this->actingAs($actor);

        $po = app(PurchaseOrderService::class)->createSubcontractorDraft([
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-07',
            'lines' => [['rab_item_id' => $item->id, 'quantity' => '80.0000', 'unit_price' => '500000.00']],
        ], $actor);

        Livewire::test(EditPurchaseOrder::class, ['record' => $po->id])
            ->fillForm([
                'lines' => [[
                    'rab_item_id' => $item->id,
                    'quantity' => '90.0000',
                    'unit_price' => '500000.00',
                ]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $po->fresh();
        $this->assertSame('subcontractor', $fresh->type);
        $this->assertSame($subkon->id, (int) $fresh->subcontractor_id);
        $this->assertNull($fresh->supplier_id);
        $this->assertSame('90.0000', (string) $fresh->lines->sole()->quantity);
        $this->assertSame('45000000.00', $fresh->totalAmount());
        $this->assertSame('Draft', $fresh->status);
        $this->assertNull($fresh->number);
    }

    /**
     * Buat baris MRQ Submitted untuk satu material proyek.
     */
    private function submittedRequestLine(Project $project, Material $material, User $actor): PurchaseRequestLine
    {
        $prService = app(PurchaseRequestService::class);
        $pr = $prService->create([
            'project_id' => $project->id,
            'lines' => [['material_id' => $material->id, 'quantity' => '100.0000']],
        ], $actor);
        $prService->submit($pr->id, $actor);

        return $pr->fresh()->lines->sole();
    }

    private function purchaseOrderRegistryCount(): int
    {
        return IssuedDocumentNumber::query()
            ->where('document_type', 'PURCHASE_ORDER')
            ->count();
    }

    private function purchaseOrderAuditCount(int $purchaseOrderId, string $event): int
    {
        return AuditLog::query()
            ->where('auditable_type', PurchaseOrder::class)
            ->where('auditable_id', $purchaseOrderId)
            ->where('event', $event)
            ->count();
    }

    /**
     * Skenario dasar KNS/JKT/PRJ001 dengan RabItem pekerjaan volume
     * 100.0000, subkontraktor aktif se-scope, dan aktor se-scope.
     *
     * @return array{Company, Branch, Project, Unit, RabItem, Subcontractor, User}
     */
    private function scenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'm3']);
        $revision = RabRevision::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'project_id' => $project->id,
        ]);
        $item = RabItem::factory()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'project_id' => $project->id, 'rab_revision_id' => $revision->id,
            'unit_id' => $unit->id, 'volume' => '100.0000', 'unit_price' => '500000.00',
        ]);
        $subkon = Subcontractor::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $item, $subkon, $actor];
    }
}

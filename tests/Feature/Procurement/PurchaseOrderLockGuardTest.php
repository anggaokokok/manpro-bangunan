<?php

namespace Tests\Feature\Procurement;

use App\Domains\Contract\Models\Project;
use App\Domains\Engineering\Models\RabItem;
use App\Domains\Engineering\Models\RabRevision;
use App\Domains\Master\Models\Branch;
use App\Domains\Master\Models\Company;
use App\Domains\Master\Models\Material;
use App\Domains\Master\Models\Subcontractor;
use App\Domains\Master\Models\Supplier;
use App\Domains\Master\Models\Unit;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Numbering\Services\DocumentNumberService;
use App\Domains\Procurement\Models\PurchaseOrder;
use App\Domains\Procurement\Models\PurchaseRequest;
use App\Domains\Procurement\Models\PurchaseRequestLine;
use App\Domains\Procurement\Services\PurchaseOrderService;
use App\Domains\Procurement\Services\PurchaseRequestService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Hardening PO Task 10 (butir f): createDraft/subkon mengunci baris
 * proyek PERTAMA di dalam transaksi penulis lalu me-resolusi ulang
 * baris dari angka terkunci (guard kumulatif over-order/volume);
 * issue() menjalankan ulang gate kritis/MRQ/usable pada instance
 * terkunci sesudah lock header PO. Test sekuensial mem-pin perilaku;
 * pin struktural mem-pin urutan kunci (pola Task 8/9 — sqlite tidak
 * membuktikan deadlock nyata).
 */
class PurchaseOrderLockGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_second_draft_cannot_over_order_same_mrq_line(): void
    {
        // MRQ Submitted baris M qty 10.0000. Draft PO-1 qty 10.0000
        // untuk M -> sukses. Draft PO-2 qty 1.0000 untuk M ->
        // DomainException over-order existing
        // (PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY), nol PO
        // kedua tertulis.
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->materialScenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);
        $requestLine = $this->submittedRequestLine($project, $material, $actor, '10.0000');

        $payload = static fn (string $quantity): array => [
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $material->id,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => $quantity, 'unit_price' => '1000.00',
            ]],
        ];

        $service->createDraft($payload('10.0000'), $actor);
        $countAfterFirst = PurchaseOrder::query()->count();

        try {
            $service->createDraft($payload('1.0000'), $actor);
            $this->fail('Draft kedua yang over-order harus PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_ORDER_LINE_EXCEEDS_REQUEST_QUANTITY', $e->getMessage());
        }

        $this->assertSame($countAfterFirst, PurchaseOrder::query()->count());
    }

    public function test_subcontractor_draft_rechecks_rab_volume_under_project_lock(): void
    {
        // Dua Draft subkon untuk RabItem yang sama: kumulatif kedua
        // menembus volume item -> penolakan Draft kedua di dalam
        // resolusi ulang terkunci proyek.
        [$company, $branch, $project, $unit, $item, $subkon, $actor] = $this->subcontractorScenario();
        $this->useCompanyContext($actor);
        $service = app(PurchaseOrderService::class);

        $payload = static fn (string $quantity): array => [
            'project_id' => $project->id, 'subcontractor_id' => $subkon->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'rab_item_id' => $item->id,
                'quantity' => $quantity, 'unit_price' => '500000.00',
            ]],
        ];

        $service->createSubcontractorDraft($payload('60.0000'), $actor);
        $countAfterFirst = PurchaseOrder::query()->count();

        try {
            $service->createSubcontractorDraft($payload('50.0000'), $actor);
            $this->fail('Draft subkon kedua yang menembus volume RAB harus SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME.');
        } catch (DomainException $e) {
            $this->assertSame('SUBCONTRACTOR_QUANTITY_EXCEEDS_RAB_VOLUME', $e->getMessage());
        }

        $this->assertSame($countAfterFirst, PurchaseOrder::query()->count());
    }

    public function test_issue_rechecks_mrq_on_locked_lines_after_mrq_cancelled(): void
    {
        // PO Draft atas baris MRQ dibuat; MRQ induk berubah menjadi
        // Cancelled SESUDAH fail-fast issue() tetapi SEBELUM/saat
        // transaksi terkunci berjalan (disimulasikan tepat di titik
        // alokasi nomor P-12 sesudah fail-fast); issue() wajib
        // menolak PURCHASE_REQUEST_NOT_SUBMITTED dari recheck pada
        // baris terkunci dan status PO tetap Draft tanpa nomor.
        // PurchaseRequestService::cancel menolak MRQ yang dirujuk
        // PO, jadi fixture membalik status langsung (pola
        // PurchaseOrderTest::test_issue_rejects_when_parent_mrq_cancelled_after_draft).
        [$company, $branch, $project, $unit, $material, $supplier, $actor] = $this->materialScenario();
        $this->useCompanyContext($actor);
        $poService = app(PurchaseOrderService::class);
        $requestLine = $this->submittedRequestLine($project, $material, $actor, '100.0000');

        $draft = $poService->createDraft([
            'project_id' => $project->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-03-06',
            'lines' => [[
                'material_id' => $material->id,
                'purchase_request_line_id' => $requestLine->id,
                'quantity' => '10.0000', 'unit_price' => '1000.00',
            ]],
        ], $actor);

        $numbering = Mockery::mock(DocumentNumberService::class);
        $numbering->shouldReceive('next')
            ->once()
            ->andReturnUsing(static function () use ($requestLine): string {
                $requestLine->purchaseRequest->forceFill([
                    'status' => PurchaseRequest::STATUS_CANCELLED,
                ])->saveQuietly();

                return 'PRJ001-PO-TESTGAP';
            });
        $this->app->instance(DocumentNumberService::class, $numbering);
        $issuingService = app(PurchaseOrderService::class);

        try {
            $issuingService->issue($draft->id, $actor);
            $this->fail('MRQ induk Cancelled sesudah fail-fast harus menolak issue dari recheck terkunci.');
        } catch (DomainException $e) {
            $this->assertSame('PURCHASE_REQUEST_NOT_SUBMITTED', $e->getMessage());
        }

        $this->assertSame('Draft', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->number);
    }

    public function test_create_locks_project_first_and_reresolves_lines_inside_transaction(): void
    {
        // Pin struktural urutan kunci create (brief Task 10): di
        // dalam DB::transaction penulis, baris proyek dikunci
        // lockForUpdate PERTAMA (lockProject), Closed dicek pada
        // instance terkunci, lalu baris di-resolusi ulang dari
        // angka terkunci sebelum header+baris ditulis — untuk
        // createDraft maupun createSubcontractorDraft.
        $source = (string) file_get_contents(base_path('app/Domains/Procurement/Services/PurchaseOrderService.php'));

        foreach ([
            'function createDraft(' => 'resolveLines($data[\'lines\'] ?? null, $lockedProject, null)',
            'function createSubcontractorDraft(' => 'resolveSubcontractorLines($data[\'lines\'] ?? null, $lockedProject, null)',
        ] as $marker => $reresolve) {
            $start = strpos($source, $marker);
            $this->assertNotFalse($start, "Method {$marker} tidak ditemukan.");
            $segment = substr($source, (int) $start, 4500);

            $txPos = strpos($segment, 'DB::transaction');
            $lockPos = strpos($segment, '$this->lockProject(');
            $closedPos = strpos($segment, 'assertProjectNotClosed($lockedProject)');
            $resolvePos = strpos($segment, $reresolve);

            $this->assertNotFalse($txPos, "{$marker}: transaksi penulis tidak ditemukan.");
            $this->assertNotFalse($lockPos, "{$marker}: lockProject tidak ditemukan.");
            $this->assertNotFalse($closedPos, "{$marker}: Closed pada instance terkunci tidak ditemukan.");
            $this->assertNotFalse($resolvePos, "{$marker}: resolusi ulang baris dari proyek terkunci tidak ditemukan.");
            $this->assertLessThan($lockPos, $txPos, "{$marker}: kunci proyek harus di dalam transaksi penulis.");
            $this->assertGreaterThan($txPos, $lockPos, "{$marker}: kunci proyek harus sesudah transaksi dibuka.");
            $this->assertGreaterThan($lockPos, $closedPos, "{$marker}: Closed dicek pada instance terkunci.");
            $this->assertGreaterThan($closedPos, $resolvePos, "{$marker}: resolusi ulang wajib sesudah kunci+Closed.");
        }

        // Helper lockProject memakai lockForUpdate pola existing.
        $this->assertMatchesRegularExpression(
            '/function lockProject\(int \$projectId\): Project\s*\{.*lockForUpdate/s',
            $source,
        );
    }

    public function test_issue_reruns_gates_on_locked_instance_inside_transaction(): void
    {
        // Pin struktural issue (brief Task 10): sesudah
        // lockPurchaseOrder + scope/Closed/Draft pada instance
        // terkunci, baris PO terkunci dimuat dan gate yang sama
        // dengan fail-fast dijalankan ulang sebelum status/nomor
        // ditulis.
        $source = (string) file_get_contents(base_path('app/Domains/Procurement/Services/PurchaseOrderService.php'));
        $start = strpos($source, 'function issue(');
        $this->assertNotFalse($start);
        $segment = substr($source, (int) $start, 6500);

        $lockPos = strpos($segment, '$this->lockPurchaseOrder($purchaseOrderId)');
        $recheckPos = strpos($segment, '$this->resolveUsableSupplierId($locked->supplier_id, $lockedProject)');
        $issuablePos = strpos($segment, '$this->resolveIssuableLines($lockedLines, $lockedProject)');
        $criticalPos = strpos($segment, '$this->assertCriticalMaterialsApproved($resolvedLockedLines, $lockedProject)');
        $subkonPos = strpos($segment, '$this->assertSubcontractorLinesStillUsable($lockedLines, $lockedProject)');
        $writePos = strpos($segment, '$locked->status = PurchaseOrder::STATUS_ISSUED');

        foreach ([$lockPos, $recheckPos, $issuablePos, $criticalPos, $subkonPos, $writePos] as $pos) {
            $this->assertNotFalse($pos);
        }
        $this->assertGreaterThan($lockPos, $recheckPos);
        $this->assertGreaterThan($lockPos, $issuablePos);
        $this->assertGreaterThan($lockPos, $criticalPos);
        $this->assertGreaterThan($lockPos, $subkonPos);
        $this->assertGreaterThan($recheckPos, $writePos);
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
     * @return array{Company, Branch, Project, Unit, Material, Supplier, User}
     */
    private function materialScenario(): array
    {
        $company = Company::factory()->create(['code' => 'KNS']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'JKT']);
        $project = Project::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'PRJ001']);
        $unit = Unit::factory()->create(['company_id' => $company->id, 'symbol' => 'sak']);
        $material = Material::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'unit_id' => $unit->id, 'is_critical' => false]);
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $actor = User::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        return [$company, $branch, $project, $unit, $material, $supplier, $actor];
    }

    /**
     * @return array{Company, Branch, Project, Unit, RabItem, Subcontractor, User}
     */
    private function subcontractorScenario(): array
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
